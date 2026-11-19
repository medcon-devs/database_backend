<?php

namespace App\Http\Controllers\Email;

use App\Exports\EmailCampaignRecipientsExport;
use App\Http\Controllers\Concerns\EmailApiResponses;
use App\Http\Controllers\Controller;
use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailEvent;
use App\Services\Email\EmailAudienceService;
use App\Services\Email\EmailCampaignSender;
use App\Services\Email\EmailCampaignService;
use App\Services\Email\EmailFolderService;
use Illuminate\Support\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class EmailCampaignController extends Controller
{
    use EmailApiResponses;

    private const RECIPIENT_STATUSES = ['pending', 'queued', 'sent', 'delivered', 'opened', 'clicked', 'bounced', 'complained', 'unsubscribed', 'failed', 'suppressed'];

    public function __construct(private EmailCampaignService $campaigns, private EmailFolderService $folderService) {}

    public function index(Request $request)
    {
        $input = $request->validate([
            'status' => ['nullable', Rule::in(['draft', 'scheduled', 'sending', 'sent', 'cancelled', 'failed'])],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
            // A folder id, or "none" for campaigns that are not in any folder. Omit for every campaign.
            'folder_id' => ['nullable', 'regex:/^(none|\d+)$/'],
            'include_subfolders' => ['nullable', 'boolean'],
        ]);
        $folders = $this->folderService->all();
        $page = EmailCampaign::with('creator:id,name')
            ->when($input['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when(($input['folder_id'] ?? null) === 'none', fn ($query) => $query->whereNull('folder_id'))
            ->when(isset($input['folder_id']) && $input['folder_id'] !== 'none', function ($query) use ($input, $folders) {
                $id = (int) $input['folder_id'];
                $ids = ! empty($input['include_subfolders']) ? $this->folderService->withDescendants($id, $folders) : [$id];
                $query->whereIn('folder_id', $ids);
            })
            ->latest('id')
            ->paginate((int) ($input['per_page'] ?? 25));
        $stats = $this->campaigns->stats(collect($page->items())->pluck('id'));

        return $this->paginated(
            $page,
            collect($page->items())->map(fn (EmailCampaign $campaign) => $this->campaigns->serialize($campaign, $stats[$campaign->id] ?? [], false, $folders))->all(),
            'Email campaigns retrieved successfully.'
        );
    }

    public function store(Request $request)
    {
        $input = $request->validate($this->rules(false));
        $campaign = $this->campaigns->create($input, $request->user()->id);

        return $this->ok($this->campaigns->serialize($campaign->load('creator:id,name')), 'Email campaign created successfully.', 201);
    }

    public function show(EmailCampaign $campaign)
    {
        return $this->ok($this->campaigns->serialize($campaign->load('creator:id,name')), 'Email campaign retrieved successfully.');
    }

    public function update(Request $request, EmailCampaign $campaign)
    {
        if (! $campaign->isEditable()) {
            return $this->notEditable();
        }
        $input = $request->validate($this->rules(true));
        try {
            $campaign = $this->campaigns->update($campaign, $input);
        } catch (\LogicException) {
            return $this->notEditable();
        }

        return $this->ok($this->campaigns->serialize($campaign->load('creator:id,name')), 'Email campaign updated successfully.');
    }

    /** Copy a campaign as a new draft. Optional folder_id (null = no folder); default: next to the original. */
    public function duplicate(Request $request, EmailCampaign $campaign)
    {
        $input = $request->validate(['folder_id' => ['nullable', 'integer', Rule::exists('email_campaign_folders', 'id')]]);
        $copy = $this->campaigns->duplicate($campaign, $request->user()->id, $input['folder_id'] ?? null, $request->has('folder_id'));

        return $this->ok($this->campaigns->serialize($copy->load('creator:id,name')), 'Email campaign duplicated successfully.', 201);
    }

    public function destroy(EmailCampaign $campaign)
    {
        if ($campaign->status !== EmailCampaign::STATUS_DRAFT) {
            return $this->failure('EMAIL_CAMPAIGN_NOT_DRAFT', 'Only draft campaigns can be deleted.', 409);
        }
        $campaign->delete();

        return $this->ok(null, 'Email campaign deleted successfully.');
    }

    public function previewAudience(Request $request, EmailAudienceService $audience)
    {
        $input = $request->validate($this->audienceRules(''));
        if (empty($input['contact_ids']) && empty($input['tag_ids'])) {
            return $this->failure('EMAIL_AUDIENCE_EMPTY', 'Choose at least one contact or tag.', 422, ['errors' => ['tag_ids' => ['Choose at least one contact or tag.']]]);
        }

        return $this->ok(
            $audience->preview($input['contact_ids'] ?? [], $input['tag_ids'] ?? [], $input['exclude_tag_ids'] ?? []),
            'Email audience preview calculated successfully.'
        );
    }

    /** Values the system pre-fills for a test address (the user may edit them before sending). */
    public function testValues(Request $request, EmailCampaign $campaign)
    {
        $input = $request->validate(['email' => ['required', 'email:filter', 'max:255']]);

        return $this->ok(
            array_merge(['placeholders' => $this->campaigns->placeholders($campaign)], $this->campaigns->testValues($campaign, $input['email'])),
            'Test values prepared successfully.'
        );
    }

    public function sendTest(Request $request, EmailCampaign $campaign)
    {
        $input = $request->validate([
            'emails' => ['required', 'array', 'min:1', 'max:5'],
            'emails.*' => ['required', 'email:filter', 'max:255', 'distinct'],
            'values' => ['nullable', 'array', 'max:100'],
            'values.*' => ['nullable', 'string', 'max:2000'],
        ]);
        $results = $this->campaigns->sendTest($campaign, $input['emails'], $input['values'] ?? null);
        $failed = collect($results)->where('sent', false);
        if ($failed->count() === count($results)) {
            return $this->failure('EMAIL_TEST_FAILED', 'The test email could not be sent: '.$failed->first()['error'], 502, ['data' => $results]);
        }

        return $this->ok($results, $failed->isEmpty() ? 'Test email sent successfully.' : 'Some test emails could not be sent.');
    }

    /**
     * Send now (no body) or schedule ({"scheduled_at": ISO-8601 UTC}).
     */
    public function send(Request $request, EmailCampaign $campaign, EmailCampaignSender $sender)
    {
        if (! $campaign->isEditable()) {
            return $this->failure('EMAIL_CAMPAIGN_CANNOT_BE_SENT', 'This campaign has already been sent, cancelled or is sending.', 409);
        }
        $input = $request->validate(['scheduled_at' => ['nullable', 'date', 'after:now', 'before:+1 year']]);

        if (! config('email_marketing.bulk_sending_enabled')) {
            return $this->failure('EMAIL_BULK_SENDING_DISABLED', 'Campaign sending is disabled on this server (EMAIL_BULK_SENDING_ENABLED=false). Test emails still work.', 423);
        }
        if (config('email_marketing.require_async_queue') && config('queue.default') === 'sync') {
            return $this->failure('EMAIL_QUEUE_REQUIRED', 'A background queue worker is required to send campaigns (QUEUE_CONNECTION is "sync").', 409);
        }
        if (trim($campaign->subject) === '' || trim(strip_tags($campaign->html)) === '' && ! preg_match('/<img\b/i', $campaign->html)) {
            return $this->failure('EMAIL_CONTENT_INCOMPLETE', 'Add a subject line and the email HTML before sending.', 422);
        }
        if ($errors = $this->campaigns->mappingErrors($campaign)) {
            return $this->failure('EMAIL_VARIABLES_INCOMPLETE', 'Choose a value for every placeholder before sending.', 422, ['errors' => ['variables' => array_values($errors)], 'data' => ['variable_errors' => $errors]]);
        }
        if (empty($campaign->contact_ids) && empty($campaign->tag_ids)) {
            return $this->failure('EMAIL_AUDIENCE_EMPTY', 'Choose at least one contact or tag before sending.', 422);
        }
        // Always send from the campaign's sender profile (or the default one), even for drafts saved earlier.
        $campaign->update($this->campaigns->fixedSender($campaign->sender_profile_id));
        if (! app(\App\Services\Email\EmailSenderService::class)->allows($campaign->from_email)) {
            return $this->failure('EMAIL_SENDER_NOT_VERIFIED', 'The sender address must use a verified domain.', 422);
        }

        if (app(\App\Services\Email\EmailDomainHealthService::class)->isSenderPaused($campaign->from_email)) {
            return $this->failure('EMAIL_DOMAIN_PAUSED', 'Sending from this domain is paused. Resume it in Email > Domains first.', 422);
        }

        $result = isset($input['scheduled_at'])
            // The app and database store naive datetimes in app.timezone (Asia/Dubai):
            // convert the incoming ISO/UTC instant to that zone, never store UTC wall time.
            ? $sender->schedule($campaign, Carbon::parse($input['scheduled_at'])->setTimezone(config('app.timezone')))
            : $sender->sendNow($campaign);
        if (! $result) {
            return $this->failure('EMAIL_CAMPAIGN_CANNOT_BE_SENT', 'This campaign is no longer editable.', 409);
        }

        return $this->ok(
            $this->campaigns->serialize($result->load('creator:id,name')),
            isset($input['scheduled_at']) ? 'Email campaign scheduled successfully.' : 'Email campaign queued for sending.',
            202
        );
    }

    public function cancel(EmailCampaign $campaign, EmailCampaignSender $sender)
    {
        $cancelled = $sender->cancel($campaign);
        if (! $cancelled) {
            return $this->failure('EMAIL_CAMPAIGN_CANNOT_BE_CANCELLED', 'Only scheduled or sending campaigns can be cancelled.', 409);
        }

        return $this->ok($this->campaigns->serialize($cancelled->load('creator:id,name')), 'Email campaign cancelled.');
    }

    public function recipients(Request $request, EmailCampaign $campaign)
    {
        $input = $request->validate($this->recipientFilterRules());
        $page = $this->recipientQuery($campaign, $input)->latest('id')->paginate((int) ($input['per_page'] ?? 50));

        return $this->paginated(
            $page,
            collect($page->items())->map(fn (EmailCampaignRecipient $recipient) => [
                'id' => $recipient->id,
                'email' => $recipient->email,
                'firstname' => $recipient->firstname,
                'lastname' => $recipient->lastname,
                'contact_id' => $recipient->csv_data_id,
                'status' => $recipient->status,
                'sent_at' => $recipient->sent_at?->toIso8601String(),
                'delivered_at' => $recipient->delivered_at?->toIso8601String(),
                'opened_at' => $recipient->opened_at?->toIso8601String(),
                'clicked_at' => $recipient->clicked_at?->toIso8601String(),
                'bounced_at' => $recipient->bounced_at?->toIso8601String(),
                'error_message' => $recipient->error_message,
            ])->all(),
            'Email campaign recipients retrieved successfully.'
        );
    }

    public function exportRecipients(Request $request, EmailCampaign $campaign)
    {
        $input = $request->validate($this->recipientFilterRules());

        return Excel::download(
            new EmailCampaignRecipientsExport($this->recipientQuery($campaign, $input)->orderBy('id')),
            'email-campaign-'.$campaign->id.'-recipients-'.now()->format('Y-m-d').'.xlsx'
        );
    }

    public function links(EmailCampaign $campaign)
    {
        $links = EmailEvent::query()
            ->where('email_campaign_id', $campaign->id)
            ->where('event_type', 'click')
            ->whereNotNull('link_hash')
            ->groupBy('link_hash')
            ->selectRaw('MIN(link_url) as url, COUNT(*) as clicks, COUNT(DISTINCT email_campaign_recipient_id) as unique_clicks')
            ->orderByDesc('clicks')
            ->get()
            ->map(fn ($row) => ['url' => $row->url, 'clicks' => (int) $row->clicks, 'unique_clicks' => (int) $row->unique_clicks]);

        return $this->ok($links, 'Email campaign link statistics retrieved successfully.');
    }

    private function recipientQuery(EmailCampaign $campaign, array $input)
    {
        return $campaign->recipients()->when($input['status'] ?? null, fn ($query, $status) => $query->where('status', $status));
    }

    private function rules(bool $updating): array
    {
        $required = $updating ? 'sometimes' : 'required';

        return array_merge([
            'name' => [$required, 'string', 'max:150'],
            // Subject and HTML may be empty while a draft is being written (autosave);
            // they are checked again when the campaign is sent.
            'subject' => ['nullable', 'string', 'max:255'],
            'preheader' => ['nullable', 'string', 'max:255'],
            'from_name' => ['nullable', 'string', 'max:150'],
            // from_email / reply_to come from the chosen sender profile and are ignored if sent.
            'sender_profile_id' => ['nullable', 'integer', Rule::exists('email_sender_profiles', 'id'), function (string $attribute, mixed $value, \Closure $fail) {
                if ($value && ! app(\App\Services\Email\EmailSenderService::class)->usable(\App\Models\EmailSenderProfile::with('domain')->find($value))) {
                    $fail('This sender profile belongs to a domain that is not verified yet.');
                }
            }],
            'template_id' => ['nullable', 'integer', Rule::exists('email_templates', 'id')],
            // Only used when creating; use POST email/campaigns/move to change it later.
            'folder_id' => ['nullable', 'integer', Rule::exists('email_campaign_folders', 'id')],
            'html' => ['nullable', 'string', 'max:1000000'],
            // Planned send time saved on a draft (does NOT schedule it: only POST /send does). null clears it.
            'scheduled_at' => ['nullable', 'date', 'after:now', 'before:+1 year'],
            'variables' => ['nullable', 'array', 'max:100'],
            'variables.*' => ['array'],
            'variables.*.source' => ['required', Rule::in(['field', 'text'])],
            'variables.*.field' => ['nullable', 'string', 'max:50'],
            'variables.*.fallback' => ['nullable', 'string', 'max:500'],
            'variables.*.value' => ['nullable', 'string', 'max:2000'],
            'audience' => [$updating ? 'sometimes' : 'nullable', 'array'],
        ], $this->audienceRules('audience.'));
    }

    private function audienceRules(string $prefix): array
    {
        return [
            $prefix.'contact_ids' => ['nullable', 'array', 'max:50000'],
            $prefix.'contact_ids.*' => ['integer'],
            $prefix.'tag_ids' => ['nullable', 'array', 'max:100'],
            $prefix.'tag_ids.*' => ['integer', Rule::exists('tags', 'id')],
            $prefix.'exclude_tag_ids' => ['nullable', 'array', 'max:100'],
            $prefix.'exclude_tag_ids.*' => ['integer', Rule::exists('tags', 'id')],
        ];
    }

    private function recipientFilterRules(): array
    {
        return [
            'status' => ['nullable', Rule::in(self::RECIPIENT_STATUSES)],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    private function notEditable()
    {
        return $this->failure('EMAIL_CAMPAIGN_ALREADY_STARTED', 'Campaign sending has already started and it can no longer be edited.', 409);
    }
}
