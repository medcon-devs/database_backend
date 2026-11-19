<?php

namespace App\Services\Email;

use App\Models\CSVData;
use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailTemplate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Campaign CRUD, serialisation for the frontend, statistics and test emails.
 * Bulk sending lives in the sending engine (stage 4).
 */
class EmailCampaignService
{
    public function __construct(
        private EmailVariableService $variables,
        private EmailComposer $composer,
        private EmailTransport $transport,
        private EmailFolderService $folderService,
        private EmailSenderService $senders,
    ) {}

    public function create(array $input, int $userId): EmailCampaign
    {
        $input = $this->withTemplateDefaults($input);
        // Drafts are saved automatically while the user is still typing, so they may be incomplete.
        $subject = (string) ($input['subject'] ?? '');
        $html = (string) ($input['html'] ?? '');
        $placeholders = $this->variables->extract($subject, $input['preheader'] ?? null, $html);
        $audience = $input['audience'] ?? [];

        return EmailCampaign::create(array_merge([
            'name' => $input['name'],
            'subject' => $subject,
            'preheader' => $input['preheader'] ?? null,
            'from_name' => ($input['from_name'] ?? null) ?: $this->senders->fromNameFor($input['sender_profile_id'] ?? null),
            'template_id' => $input['template_id'] ?? null,
            'folder_id' => $input['folder_id'] ?? null,
            'html' => $html,
            'variables' => $this->variables->normalizeMapping($placeholders, $input['variables'] ?? []),
            'contact_ids' => $this->ids($audience['contact_ids'] ?? []),
            'tag_ids' => $this->ids($audience['tag_ids'] ?? []),
            'exclude_tag_ids' => $this->ids($audience['exclude_tag_ids'] ?? []),
            'status' => EmailCampaign::STATUS_DRAFT,
            'created_by' => $userId,
        ], $this->fixedSender($input['sender_profile_id'] ?? null)));
    }

    /** @throws \LogicException when the campaign is no longer editable */
    public function update(EmailCampaign $campaign, array $input): EmailCampaign
    {
        return DB::transaction(function () use ($campaign, $input) {
            $campaign = EmailCampaign::lockForUpdate()->findOrFail($campaign->id);
            if (! $campaign->isEditable()) {
                throw new \LogicException('Campaign sending has already started.');
            }

            $attributes = collect($input)->only(['name', 'subject', 'preheader', 'from_name', 'template_id', 'html'])->all();
            // Empty strings arrive as null (ConvertEmptyStringsToNull); the columns are NOT NULL.
            foreach (['subject', 'html'] as $column) {
                if (array_key_exists($column, $attributes)) {
                    $attributes[$column] = (string) $attributes[$column];
                }
            }
            if (array_key_exists('from_name', $attributes) && ! $attributes['from_name']) {
                $attributes['from_name'] = config('email_marketing.from_name');
            }
            // The sender address comes from the chosen sender profile, never from free text sent by the client.
            $profileChanged = array_key_exists('sender_profile_id', $input) && $input['sender_profile_id'] !== $campaign->sender_profile_id;
            $attributes += $this->fixedSender(array_key_exists('sender_profile_id', $input) ? $input['sender_profile_id'] : $campaign->sender_profile_id);
            // Picking another profile also switches the display name, unless a name was sent with it.
            if ($profileChanged && ! array_key_exists('from_name', $attributes)) {
                $attributes['from_name'] = $this->senders->fromNameFor($attributes['sender_profile_id']);
            }
            // A planned send time on a draft. The status stays "draft": the scheduler only starts
            // campaigns that were explicitly scheduled through POST /send. Stored in app.timezone.
            if (array_key_exists('scheduled_at', $input)) {
                $attributes['scheduled_at'] = $input['scheduled_at']
                    ? \Illuminate\Support\Carbon::parse($input['scheduled_at'])->setTimezone(config('app.timezone'))
                    : null;
            }
            if (array_key_exists('audience', $input)) {
                $audience = $input['audience'] ?? [];
                $attributes['contact_ids'] = $this->ids($audience['contact_ids'] ?? []);
                $attributes['tag_ids'] = $this->ids($audience['tag_ids'] ?? []);
                $attributes['exclude_tag_ids'] = $this->ids($audience['exclude_tag_ids'] ?? []);
            }

            $campaign->fill($attributes);
            // Re-derive the mapping so removed placeholders disappear and new ones stay unmapped.
            $placeholders = $this->variables->extract($campaign->subject, $campaign->preheader, $campaign->html);
            $campaign->variables = $this->variables->normalizeMapping(
                $placeholders,
                array_key_exists('variables', $input) ? ($input['variables'] ?? []) : ($campaign->variables ?? [])
            );
            $campaign->save();

            return $campaign->fresh();
        });
    }

    /** Sender address, reply-to and profile id stored on a campaign (null profile = the default one). */
    public function fixedSender(?int $profileId = null): array
    {
        return $this->senders->attributes($profileId);
    }

    /** Make a copy of a campaign as a new draft: same content, variables and audience, no results. */
    public function duplicate(EmailCampaign $source, int $userId, ?int $folderId = null, bool $chooseFolder = false): EmailCampaign
    {
        return EmailCampaign::create(array_merge([
            'name' => mb_substr('Copy of '.$source->name, 0, 150),
            'subject' => $source->subject,
            'preheader' => $source->preheader,
            'from_name' => $source->from_name ?: $this->senders->fromNameFor($source->sender_profile_id),
            'template_id' => $source->template_id,
            // Copied next to the original unless a folder (or "no folder") was chosen explicitly.
            'folder_id' => $chooseFolder ? $folderId : $source->folder_id,
            'html' => $source->html,
            'variables' => $source->variables,
            'contact_ids' => $source->contact_ids,
            'tag_ids' => $source->tag_ids,
            'exclude_tag_ids' => $source->exclude_tag_ids,
            'status' => EmailCampaign::STATUS_DRAFT,
            'created_by' => $userId,
        ], $this->fixedSender($source->sender_profile_id)));
    }

    /** @return list<string> */
    public function placeholders(EmailCampaign|EmailTemplate $item): array
    {
        return $this->variables->extract($item->subject, $item->preheader, $item->html);
    }

    /** @return array<string, string> placeholder => problem */
    public function mappingErrors(EmailCampaign $campaign): array
    {
        return $this->variables->mappingErrors($this->placeholders($campaign), $campaign->variables ?? []);
    }

    /**
     * Values pre-filled in the test-email form: from the contact owning that address
     * when one exists, otherwise from fixed texts, fallbacks or a readable sample.
     */
    public function testValues(EmailCampaign $campaign, string $email): array
    {
        $contact = CSVData::query()->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])->first();
        $values = [];
        foreach ($this->placeholders($campaign) as $name) {
            $mapping = ($campaign->variables ?? [])[$name] ?? null;
            if (($mapping['source'] ?? null) === 'text') {
                $values[$name] = (string) ($mapping['value'] ?? '');
            } elseif (($mapping['source'] ?? null) === 'field') {
                $field = $mapping['field'];
                $value = $contact ? trim((string) $contact->{$field}) : '';
                $values[$name] = $value !== '' ? $value : ($contact ? (string) ($mapping['fallback'] ?? '') : $this->sample($field));
            } else {
                $values[$name] = '';
            }
        }

        return ['values' => $values, 'contact_found' => (bool) $contact, 'contact_id' => $contact?->id];
    }

    /**
     * Send the campaign as a test to a few addresses. Values may be edited by the user;
     * missing ones are filled the same way as testValues().
     *
     * @param  list<string>  $emails
     * @return list<array{email: string, sent: bool, message_id?: string, error?: string}>
     */
    public function sendTest(EmailCampaign $campaign, array $emails, ?array $values = null): array
    {
        $results = [];
        foreach ($emails as $email) {
            $resolved = array_merge(
                $this->testValues($campaign, $email)['values'],
                array_map('strval', array_filter($values ?? [], 'is_scalar'))
            );
            $message = $this->composer->compose(
                $this->content($campaign),
                $email,
                [],
                'test-preview-'.$campaign->id,
                ['campaign_id' => (string) $campaign->id, 'kind' => 'test'],
                test: true,
                overrideValues: $resolved,
            );
            try {
                $results[] = ['email' => $email, 'sent' => true, 'message_id' => $this->transport->send($message)];
            } catch (EmailTransportException $exception) {
                $results[] = ['email' => $email, 'sent' => false, 'error' => $exception->getMessage()];
            }
        }

        return $results;
    }

    /** Content array understood by EmailComposer. */
    public function content(EmailCampaign $campaign): array
    {
        return [
            'subject' => $campaign->subject,
            'preheader' => $campaign->preheader,
            'html' => $campaign->html,
            'variables' => $campaign->variables ?? [],
            'from_name' => $campaign->from_name,
            'from_email' => $campaign->from_email,
            'reply_to' => $campaign->reply_to,
            'sender_profile_id' => $campaign->sender_profile_id,
        ];
    }

    /** @return array<int, array<string, int>> campaign id => stats */
    public function stats(Collection|array $campaignIds): array
    {
        $ids = collect($campaignIds)->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return EmailCampaignRecipient::query()
            ->whereIn('email_campaign_id', $ids)
            ->groupBy('email_campaign_id')
            ->selectRaw('email_campaign_id,
                SUM(sent_at IS NOT NULL) as sent,
                SUM(delivered_at IS NOT NULL) as delivered,
                COALESCE(SUM(open_count), 0) as opened,
                SUM(opened_at IS NOT NULL) as unique_opened,
                COALESCE(SUM(click_count), 0) as clicked,
                SUM(clicked_at IS NOT NULL) as unique_clicked,
                SUM(bounced_at IS NOT NULL) as bounced,
                SUM(complained_at IS NOT NULL) as complained,
                SUM(unsubscribed_at IS NOT NULL) as unsubscribed,
                SUM(status = \'failed\') as failed')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->email_campaign_id => collect($row->getAttributes())
                ->except('email_campaign_id')->map(fn ($value) => (int) $value)->all()])
            ->all();
    }

    /** Shape expected by the frontend (EmailCampaign in src/lib/api/email.ts). */
    public function serialize(EmailCampaign $campaign, ?array $stats = null, bool $withHtml = true, ?\Illuminate\Support\Collection $folders = null): array
    {
        $empty = ['sent' => 0, 'delivered' => 0, 'opened' => 0, 'unique_opened' => 0, 'clicked' => 0, 'unique_clicked' => 0, 'bounced' => 0, 'complained' => 0, 'unsubscribed' => 0, 'failed' => 0];
        $stats ??= $this->stats([$campaign->id])[$campaign->id] ?? [];
        $placeholders = $this->placeholders($campaign);

        return array_filter([
            'id' => $campaign->id,
            'name' => $campaign->name,
            'subject' => $campaign->subject,
            'preheader' => $campaign->preheader,
            'from_name' => $campaign->from_name,
            'from_email' => $campaign->from_email,
            'reply_to' => $campaign->reply_to,
            'sender_profile_id' => $campaign->sender_profile_id,
            'template_id' => $campaign->template_id,
            'folder_id' => $campaign->folder_id,
            'folder_path' => $this->folderService->path($campaign->folder_id, $folders),
            'html' => $withHtml ? $campaign->html : null,
            'variables' => (object) ($campaign->variables ?? []),
            'placeholders' => $placeholders,
            'variable_errors' => (object) $this->variables->mappingErrors($placeholders, $campaign->variables ?? []),
            'status' => $campaign->status,
            'audience' => [
                'contact_ids' => array_values($campaign->contact_ids ?? []),
                'tag_ids' => array_values($campaign->tag_ids ?? []),
                'exclude_tag_ids' => array_values($campaign->exclude_tag_ids ?? []),
            ],
            'recipient_count' => (int) $campaign->recipient_count,
            'excluded' => [
                'invalid_or_missing_email_count' => (int) $campaign->excluded_invalid_email_count,
                'duplicate_email_count' => (int) $campaign->excluded_duplicate_email_count,
                'unsubscribed_count' => (int) $campaign->excluded_unsubscribed_count,
                'suppressed_count' => (int) $campaign->excluded_suppressed_count,
            ],
            'stats' => array_merge($empty, $stats),
            'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
            'started_at' => $campaign->started_at?->toIso8601String(),
            'sent_at' => $campaign->sent_at?->toIso8601String(),
            'cancelled_at' => $campaign->cancelled_at?->toIso8601String(),
            'last_error' => $campaign->last_error,
            'created_by' => $campaign->relationLoaded('creator') && $campaign->creator
                ? ['id' => $campaign->creator->id, 'name' => $campaign->creator->name]
                : null,
            'created_at' => $campaign->created_at?->toIso8601String(),
            'updated_at' => $campaign->updated_at?->toIso8601String(),
        ], fn ($value, $key) => $key !== 'html' || $withHtml, ARRAY_FILTER_USE_BOTH);
    }

    private function withTemplateDefaults(array $input): array
    {
        if (empty($input['template_id'])) {
            return $input;
        }
        $template = EmailTemplate::find($input['template_id']);
        if (! $template) {
            throw ValidationException::withMessages(['template_id' => ['The selected template does not exist.']]);
        }
        $input['html'] = ($input['html'] ?? '') !== '' ? $input['html'] : $template->html;
        $input['subject'] = ($input['subject'] ?? '') !== '' ? $input['subject'] : $template->subject;
        $input['preheader'] ??= $template->preheader;
        $input['variables'] ??= $template->variables;

        return $input;
    }

    /** @return list<int> */
    private function ids(array $ids): array
    {
        return array_values(array_unique(array_map('intval', $ids)));
    }

    private function sample(string $field): string
    {
        return match ($field) {
            'firstname' => 'Ahmad',
            'lastname' => 'Hassan',
            'email' => 'doctor@example.com',
            'speciality' => 'Cardiology',
            'country' => 'United Arab Emirates',
            'phone' => '+971500000000',
            default => '',
        };
    }
}
