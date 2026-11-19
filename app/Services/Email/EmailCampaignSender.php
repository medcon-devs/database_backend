<?php

namespace App\Services\Email;

use App\Jobs\SendEmailCampaignBatch;
use App\Jobs\StartEmailCampaign;
use App\Models\CSVData;
use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailSuppression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The bulk sending engine.
 *
 *  send/schedule ──► status "sending" ──► StartEmailCampaign (snapshot recipients)
 *                                     └─► SendEmailCampaignBatch × N (waves of max_send_rate/second)
 *                                     └─► status "sent" when no recipient is pending/queued
 *
 * Run exactly ONE worker on the email queue: the per-second pacing lives in the worker.
 */
class EmailCampaignSender
{
    private const MAX_ATTEMPTS = 3;

    public function __construct(
        private EmailAudienceService $audience,
        private EmailVariableService $variables,
        private EmailCampaignService $campaigns,
        private EmailComposer $composer,
        private EmailTransport $transport,
        private EmailSendPacer $pacer,
    ) {}

    /** Mark a draft/scheduled campaign as sending and queue the start job. */
    public function sendNow(EmailCampaign $campaign): ?EmailCampaign
    {
        $sending = DB::transaction(function () use ($campaign) {
            $locked = EmailCampaign::lockForUpdate()->find($campaign->id);
            if (! $locked || ! $locked->isEditable()) {
                return null;
            }
            $locked->update(['status' => EmailCampaign::STATUS_SENDING, 'started_at' => now(), 'scheduled_at' => null, 'last_error' => null]);

            return $locked->fresh();
        });
        if ($sending) {
            StartEmailCampaign::dispatch($sending->id)->onQueue(config('email_marketing.queue'));
        }

        return $sending;
    }

    public function schedule(EmailCampaign $campaign, \DateTimeInterface $at): ?EmailCampaign
    {
        return DB::transaction(function () use ($campaign, $at) {
            $locked = EmailCampaign::lockForUpdate()->find($campaign->id);
            if (! $locked || ! $locked->isEditable()) {
                return null;
            }
            $locked->update(['status' => EmailCampaign::STATUS_SCHEDULED, 'scheduled_at' => $at, 'last_error' => null]);

            return $locked->fresh();
        });
    }

    /** Scheduled or sending campaigns can be cancelled; queued batches stop at their next wave. */
    public function cancel(EmailCampaign $campaign): ?EmailCampaign
    {
        $updated = EmailCampaign::whereKey($campaign->id)
            ->whereIn('status', [EmailCampaign::STATUS_SCHEDULED, EmailCampaign::STATUS_SENDING])
            ->update(['status' => EmailCampaign::STATUS_CANCELLED, 'cancelled_at' => now()]);

        return $updated ? $campaign->fresh() : null;
    }

    /** Called by the scheduler every minute. Returns how many campaigns were started. */
    public function dispatchDue(): int
    {
        $started = 0;
        EmailCampaign::where('status', EmailCampaign::STATUS_SCHEDULED)
            ->where('scheduled_at', '<=', now())
            ->orderBy('scheduled_at')
            ->each(function (EmailCampaign $campaign) use (&$started) {
                // A paused domain keeps its scheduled campaigns waiting until it is resumed.
                if (app(EmailDomainHealthService::class)->isSenderPaused($campaign->from_email)) {
                    return;
                }
                if ($this->sendNow($campaign)) {
                    $started++;
                }
            });

        return $started;
    }

    /**
     * Build the immutable recipient snapshot (fresh suppression state) and queue the batches.
     * Safe to run twice: an existing snapshot is reused.
     */
    public function start(int $campaignId): void
    {
        $campaign = EmailCampaign::find($campaignId);
        if (! $campaign || $campaign->status !== EmailCampaign::STATUS_SENDING) {
            return;
        }

        if (! $campaign->recipients()->exists()) {
            $this->buildSnapshot($campaign);
        }

        $batchSize = max(1, (int) config('email_marketing.batch_size', 200));
        $campaign->recipients()->where('status', 'pending')->orderBy('id')->pluck('id')
            ->chunk($batchSize)
            ->each(fn ($ids) => SendEmailCampaignBatch::dispatch($campaign->id, $ids->values()->all())->onQueue(config('email_marketing.queue')));

        $this->completeIfDone($campaign->id);
    }

    /**
     * Send one batch in waves of max_send_rate messages per second.
     *
     * @param  list<int>  $recipientIds
     * @return int|null seconds after which the job must run again, or null when finished
     */
    public function processBatch(int $campaignId, array $recipientIds): ?int
    {
        $deadline = microtime(true) + (int) config('email_marketing.batch_time_budget', 60);
        $attempts = [];

        while (true) {
            $campaign = EmailCampaign::find($campaignId);
            if (! $campaign || $campaign->status !== EmailCampaign::STATUS_SENDING) {
                return null;
            }
            if (microtime(true) >= $deadline) {
                return 0;
            }

            $wave = EmailCampaignRecipient::where('email_campaign_id', $campaignId)
                ->whereIn('id', $recipientIds)
                ->where('status', 'pending')
                ->orderBy('id')
                ->limit($this->pacer->waveSize())
                ->get();
            if ($wave->isEmpty()) {
                break;
            }
            if (($wait = $this->dailyCapWait($wave->count())) !== null) {
                return $wait;
            }

            $startedAt = microtime(true);
            $messages = $this->prepareWave($campaign, $wave);
            if ($messages !== []) {
                EmailCampaignRecipient::whereIn('id', array_keys($messages))->update(['status' => 'queued']);
                $outcome = $this->applyResults($campaign, $this->transport->sendBatch($messages), $attempts);
                if ($outcome !== null) {
                    return $outcome;
                }
            }
            $this->pacer->finishWave($startedAt);
        }

        $this->completeIfDone($campaignId);

        return null;
    }

    /** Status "sent" once no recipient is waiting. */
    public function completeIfDone(int $campaignId): void
    {
        $waiting = EmailCampaignRecipient::where('email_campaign_id', $campaignId)->whereIn('status', ['pending', 'queued'])->exists();
        if (! $waiting) {
            EmailCampaign::whereKey($campaignId)->where('status', EmailCampaign::STATUS_SENDING)
                ->update(['status' => EmailCampaign::STATUS_SENT, 'sent_at' => now()]);
        }
    }

    /**
     * Recipients stuck in "queued" (worker crashed mid-request) are NOT re-sent, to avoid
     * duplicates: after 15 minutes they are marked failed so the campaign can finish.
     */
    public function recoverStuck(): int
    {
        $stuck = EmailCampaignRecipient::where('status', 'queued')->where('updated_at', '<', now()->subMinutes(15));
        $campaignIds = (clone $stuck)->distinct()->pluck('email_campaign_id');
        $count = $stuck->update(['status' => 'failed', 'failed_at' => now(), 'error_message' => 'Sending was interrupted; delivery state is unknown.']);
        $campaignIds->each(fn ($id) => $this->completeIfDone((int) $id));

        return $count;
    }

    private function buildSnapshot(EmailCampaign $campaign): void
    {
        $rows = [];
        $now = now();
        $mapping = $campaign->variables ?? [];
        $flush = function () use (&$rows) {
            if ($rows !== []) {
                DB::table('email_campaign_recipients')->insertOrIgnore($rows);
                $rows = [];
            }
        };

        $result = $this->audience->evaluate(
            $campaign->contact_ids ?? [],
            $campaign->tag_ids ?? [],
            $campaign->exclude_tag_ids ?? [],
            function (CSVData $contact, string $email) use (&$rows, $campaign, $mapping, $now, $flush) {
                $rows[] = [
                    'email_campaign_id' => $campaign->id,
                    'csv_data_id' => $contact->id,
                    'email' => $email,
                    'firstname' => $contact->firstname,
                    'lastname' => $contact->lastname,
                    'merge_values' => json_encode($this->variables->resolve($mapping, $contact->getAttributes()), JSON_UNESCAPED_UNICODE),
                    'status' => 'pending',
                    'unsubscribe_token' => Str::random(48),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (count($rows) >= 500) {
                    $flush();
                }
            }
        );
        $flush();

        $excluded = $result['excluded'];
        $campaign->update([
            'recipient_count' => $campaign->recipients()->count(),
            'excluded_invalid_email_count' => $excluded['invalid_or_missing_email_count'],
            'excluded_duplicate_email_count' => $excluded['duplicate_email_count'],
            'excluded_unsubscribed_count' => $excluded['unsubscribed_count'] + $excluded['no_consent_count'],
            'excluded_suppressed_count' => $excluded['suppressed_bounce_count'] + $excluded['suppressed_complaint_count'] + $excluded['suppressed_manual_count'] + $excluded['archived_contact_count'],
        ]);
    }

    /**
     * Re-check every address right before sending (someone may have unsubscribed after the
     * snapshot) and build the messages.
     *
     * @return array<int, EmailMessage> keyed by recipient id
     */
    private function prepareWave(EmailCampaign $campaign, $wave): array
    {
        $emails = $wave->pluck('email')->map(fn ($email) => mb_strtolower($email))->all();
        $suppressed = EmailSuppression::whereIn('email', $emails)->pluck('email')->flip();
        $contactStatus = CSVData::whereIn('id', $wave->pluck('csv_data_id')->filter()->all())->pluck('email_marketing_status', 'id');
        $allowlist = config('email_marketing.recipient_allowlist', []);
        $content = $this->campaigns->content($campaign);

        $messages = [];
        foreach ($wave as $recipient) {
            $email = mb_strtolower($recipient->email);
            $status = $recipient->csv_data_id ? ($contactStatus[$recipient->csv_data_id] ?? 'subscribed') : 'subscribed';
            if (isset($suppressed[$email]) || $status !== 'subscribed') {
                $recipient->update(['status' => 'suppressed', 'error_message' => 'Unsubscribed or suppressed before sending.']);

                continue;
            }
            if ($allowlist !== [] && ! $this->allowed($email, $allowlist)) {
                $recipient->update(['status' => 'suppressed', 'error_message' => 'Skipped: not in EMAIL_RECIPIENT_ALLOWLIST.']);

                continue;
            }
            $messages[$recipient->id] = $this->composer->compose(
                $content,
                $recipient->email,
                [],
                $recipient->unsubscribe_token,
                ['campaign_id' => (string) $campaign->id, 'recipient_id' => (string) $recipient->id],
                overrideValues: $recipient->merge_values ?? [],
            );
        }

        return $messages;
    }

    /**
     * @param  array<int, string|EmailTransportException>  $results
     * @return int|null seconds to wait before resuming the job, or null to continue
     */
    private function applyResults(EmailCampaign $campaign, array $results, array &$attempts): ?int
    {
        $resume = null;
        foreach ($results as $recipientId => $result) {
            if (is_string($result)) {
                EmailCampaignRecipient::whereKey($recipientId)->update(['status' => 'sent', 'ses_message_id' => $result, 'sent_at' => now(), 'error_message' => null]);

                continue;
            }

            switch ($result->kind) {
                case EmailTransportException::KIND_RETRYABLE:
                    $attempts[$recipientId] = ($attempts[$recipientId] ?? 0) + 1;
                    EmailCampaignRecipient::whereKey($recipientId)->update($attempts[$recipientId] >= self::MAX_ATTEMPTS
                        ? ['status' => 'failed', 'failed_at' => now(), 'error_message' => mb_substr($result->getMessage(), 0, 2000)]
                        : ['status' => 'pending']);
                    break;
                case EmailTransportException::KIND_RECIPIENT:
                    EmailCampaignRecipient::whereKey($recipientId)->update(['status' => 'failed', 'failed_at' => now(), 'error_message' => mb_substr($result->getMessage(), 0, 2000)]);
                    break;
                case EmailTransportException::KIND_QUOTA:
                    EmailCampaignRecipient::whereKey($recipientId)->update(['status' => 'pending']);
                    $resume = max($resume ?? 0, 900);
                    break;
                default: // fatal: the whole campaign stops, recipients stay pending.
                    EmailCampaignRecipient::whereKey($recipientId)->update(['status' => 'pending']);
                    $campaign->update(['status' => EmailCampaign::STATUS_FAILED, 'last_error' => trim(($result->providerCode ? $result->providerCode.': ' : '').$result->getMessage())]);
                    $resume = $resume ?? -1;
            }
        }

        // -1 means "stop" (campaign failed); the job ends without re-queueing.
        if ($resume === -1) {
            EmailCampaignRecipient::where('email_campaign_id', $campaign->id)->where('status', 'queued')->update(['status' => 'pending']);

            return null;
        }

        return $resume;
    }

    /** Seconds to wait when the optional rolling 24h cap would be exceeded. */
    private function dailyCapWait(int $next): ?int
    {
        $cap = (int) config('email_marketing.daily_cap', 0);
        if ($cap <= 0) {
            return null;
        }
        $window = now()->subDay();
        $sent = EmailCampaignRecipient::where('sent_at', '>=', $window)->count();
        if ($sent + $next <= $cap) {
            return null;
        }
        $oldest = EmailCampaignRecipient::where('sent_at', '>=', $window)->min('sent_at');

        return max(60, min(3600, $oldest ? now()->diffInSeconds(\Illuminate\Support\Carbon::parse($oldest)->addDay(), false) : 3600));
    }

    private function allowed(string $email, array $allowlist): bool
    {
        $domain = '@'.substr(strrchr($email, '@') ?: '', 1);
        foreach ($allowlist as $entry) {
            if ($entry === $email || ($entry[0] === '@' && $entry === $domain)) {
                return true;
            }
        }

        return false;
    }
}
