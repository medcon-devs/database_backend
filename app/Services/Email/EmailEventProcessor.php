<?php

namespace App\Services\Email;

use App\Models\CSVData;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailEvent;
use App\Models\EmailSuppression;
use App\Models\EmailTransactionalMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Applies one SES event (configuration-set event publishing, or classic identity
 * notifications) to recipients, statistics, contacts and the suppression list.
 * Every SNS message is stored once; a redelivered message is ignored.
 */
class EmailEventProcessor
{
    /** Recipient status progression; a lower rank never overwrites a higher one. */
    private const RANK = ['pending' => 0, 'queued' => 1, 'sent' => 2, 'delivered' => 3, 'opened' => 4, 'clicked' => 5];

    /** Final states that engagement events must not overwrite. */
    private const TERMINAL = ['bounced', 'complained', 'unsubscribed', 'failed', 'suppressed'];

    /** @return bool false when this SNS message was already processed */
    public function process(string $snsMessageId, array $event): bool
    {
        $type = $this->type($event);
        $mail = $event['mail'] ?? [];
        $sesMessageId = $mail['messageId'] ?? null;
        $recipient = $this->recipient($mail);
        $transactional = $recipient ? null : $this->transactional($mail);
        $occurredAt = $this->occurredAt($type, $event);
        $link = $type === 'click' ? (string) ($event['click']['link'] ?? '') : '';

        return DB::transaction(function () use ($snsMessageId, $event, $type, $sesMessageId, $recipient, $transactional, $occurredAt, $link) {
            $inserted = DB::table('email_events')->insertOrIgnore([
                'sns_message_id' => $snsMessageId,
                'event_type' => $type,
                'ses_message_id' => $sesMessageId,
                'email_campaign_id' => $recipient?->email_campaign_id,
                'email_campaign_recipient_id' => $recipient?->id,
                'transactional_message_id' => $transactional?->id,
                'email' => $recipient?->email ?? ($event['mail']['destination'][0] ?? null),
                'link_url' => $link !== '' ? mb_substr($link, 0, 2000) : null,
                'link_hash' => $link !== '' ? hash('sha256', $link) : null,
                'payload' => json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'occurred_at' => $occurredAt,
                'created_at' => now(),
            ]);
            if ($inserted === 0) {
                return false;
            }

            if ($transactional) {
                $this->applyToTransactional($transactional, $type, $event, $occurredAt);
            }

            match ($type) {
                'delivery' => $this->advance($recipient, 'delivered', ['delivered_at' => $occurredAt]),
                'open' => $this->engagement($recipient, 'opened', 'open_count', 'opened_at', $occurredAt),
                'click' => $this->engagement($recipient, 'clicked', 'click_count', 'clicked_at', $occurredAt),
                'bounce' => $this->bounce($recipient, $event, $occurredAt),
                'complaint' => $this->complaint($recipient, $event, $occurredAt),
                'reject', 'rendering_failure' => $this->fail($recipient, $event, $type, $occurredAt),
                default => null, // send, delivery_delay, subscription: stored only
            };

            return true;
        });
    }

    /** SES names ("eventType" for configuration sets, "notificationType" for identities). */
    private const TYPES = [
        'Send' => 'send', 'Delivery' => 'delivery', 'Open' => 'open', 'Click' => 'click',
        'Bounce' => 'bounce', 'Complaint' => 'complaint', 'Reject' => 'reject',
        'Rendering Failure' => 'rendering_failure', 'DeliveryDelay' => 'delivery_delay',
        'Subscription' => 'subscription',
    ];

    private function type(array $event): string
    {
        $raw = (string) ($event['eventType'] ?? $event['notificationType'] ?? 'unknown');

        return self::TYPES[$raw] ?? mb_substr(strtolower(preg_replace('/[^A-Za-z]+/', '_', $raw) ?? 'unknown'), 0, 30);
    }

    /** Our recipient_id tag first (set on every campaign email), then the SES message id. */
    private function recipient(array $mail): ?EmailCampaignRecipient
    {
        $tagged = $mail['tags']['recipient_id'][0] ?? null;
        if ($tagged !== null && ctype_digit((string) $tagged)) {
            $recipient = EmailCampaignRecipient::find((int) $tagged);
            if ($recipient && (! isset($mail['messageId']) || $recipient->ses_message_id === null || $recipient->ses_message_id === $mail['messageId'])) {
                return $recipient;
            }
        }

        return isset($mail['messageId']) ? EmailCampaignRecipient::where('ses_message_id', $mail['messageId'])->first() : null;
    }

    /** Transactional emails carry our transactional_id tag (the SES message id is the fallback). */
    private function transactional(array $mail): ?EmailTransactionalMessage
    {
        $tagged = $mail['tags']['transactional_id'][0] ?? null;
        if (is_string($tagged) && $tagged !== '') {
            $message = EmailTransactionalMessage::where('public_id', $tagged)->first();
            if ($message) {
                return $message;
            }
        }

        return isset($mail['messageId']) ? EmailTransactionalMessage::where('provider_message_id', $mail['messageId'])->first() : null;
    }

    /**
     * sent < delivered. A permanent bounce or a complaint is final; a transient bounce
     * (Amazon keeps retrying) and engagement events never change the status.
     */
    private function applyToTransactional(EmailTransactionalMessage $message, string $type, array $event, Carbon $at): void
    {
        $final = [EmailTransactionalMessage::STATUS_BOUNCED, EmailTransactionalMessage::STATUS_COMPLAINED];
        $updates = match ($type) {
            'delivery' => ['delivered_at' => $message->delivered_at ?? $at]
                + (in_array($message->status, [...$final, EmailTransactionalMessage::STATUS_DELIVERED], true) ? [] : ['status' => EmailTransactionalMessage::STATUS_DELIVERED]),
            'bounce' => ($event['bounce']['bounceType'] ?? '') === 'Permanent' && $this->concerns($message, $event['bounce']['bouncedRecipients'] ?? []) && $message->status !== EmailTransactionalMessage::STATUS_COMPLAINED
                ? [
                    'status' => EmailTransactionalMessage::STATUS_BOUNCED,
                    'bounced_at' => $message->bounced_at ?? $at,
                    'bounce_type' => mb_substr('Permanent'.(isset($event['bounce']['bounceSubType']) ? '/'.$event['bounce']['bounceSubType'] : ''), 0, 40),
                    'error' => mb_substr((string) ($event['bounce']['bouncedRecipients'][0]['diagnosticCode'] ?? 'Permanent bounce'), 0, 2000),
                ] : [],
            'complaint' => $this->concerns($message, $event['complaint']['complainedRecipients'] ?? [])
                ? ['status' => EmailTransactionalMessage::STATUS_COMPLAINED, 'complained_at' => $message->complained_at ?? $at] : [],
            'reject', 'rendering_failure' => in_array($message->status, $final, true) ? [] : [
                'status' => EmailTransactionalMessage::STATUS_FAILED,
                'error_code' => 'SES_'.strtoupper($type),
                'error' => mb_substr((string) ($event['reject']['reason'] ?? $event['failure']['errorMessage'] ?? $type), 0, 2000),
            ],
            default => [],
        };
        if ($updates !== []) {
            $message->update($updates);
        }
    }

    /** A bounce/complaint about a cc/bcc address does not change the status of the main recipient. */
    private function concerns(EmailTransactionalMessage $message, array $recipients): bool
    {
        $addresses = collect($recipients)->pluck('emailAddress')->filter()->map(fn ($email) => mb_strtolower($this->bareAddress($email)));

        return $addresses->isEmpty() || $addresses->contains(mb_strtolower($message->to_email));
    }

    private function occurredAt(string $type, array $event): Carbon
    {
        $timestamp = match ($type) {
            'delivery' => $event['delivery']['timestamp'] ?? null,
            'open' => $event['open']['timestamp'] ?? null,
            'click' => $event['click']['timestamp'] ?? null,
            'bounce' => $event['bounce']['timestamp'] ?? null,
            'complaint' => $event['complaint']['timestamp'] ?? null,
            default => null,
        } ?? ($event['mail']['timestamp'] ?? null);

        // Stored as naive datetimes in app.timezone, like every other column.
        return ($timestamp ? Carbon::parse($timestamp) : now())->setTimezone(config('app.timezone'));
    }

    private function advance(?EmailCampaignRecipient $recipient, string $status, array $attributes): void
    {
        if (! $recipient) {
            return;
        }
        $updates = [];
        foreach ($attributes as $column => $value) {
            if ($recipient->{$column} === null) {
                $updates[$column] = $value;
            }
        }
        if (! in_array($recipient->status, self::TERMINAL, true) && (self::RANK[$status] ?? 0) > (self::RANK[$recipient->status] ?? 0)) {
            $updates['status'] = $status;
        }
        if ($updates !== []) {
            $recipient->update($updates);
        }
    }

    private function engagement(?EmailCampaignRecipient $recipient, string $status, string $counter, string $firstColumn, Carbon $at): void
    {
        if (! $recipient) {
            return;
        }
        EmailCampaignRecipient::whereKey($recipient->id)->increment($counter);
        // An open/click proves delivery even if the delivery event arrives later.
        $this->advance($recipient->fresh(), $status, [$firstColumn => $at, 'delivered_at' => $at]);
    }

    private function bounce(?EmailCampaignRecipient $recipient, array $event, Carbon $at): void
    {
        $bounce = $event['bounce'] ?? [];
        $type = (string) ($bounce['bounceType'] ?? 'Undetermined');
        $permanent = $type === 'Permanent';
        $addresses = collect($bounce['bouncedRecipients'] ?? [])->pluck('emailAddress')->filter()
            ->whenEmpty(fn ($collection) => $collection->push($recipient?->email))
            ->filter()->map(fn ($email) => mb_strtolower($this->bareAddress($email)))->unique();

        if ($recipient) {
            $recipient->update(array_filter([
                'bounce_type' => mb_substr($type.(isset($bounce['bounceSubType']) ? '/'.$bounce['bounceSubType'] : ''), 0, 30),
                'status' => $permanent ? 'bounced' : null,
                'bounced_at' => $permanent ? ($recipient->bounced_at ?? $at) : null,
                'error_message' => $permanent ? mb_substr((string) ($bounce['bouncedRecipients'][0]['diagnosticCode'] ?? 'Permanent bounce'), 0, 2000) : null,
            ], fn ($value) => $value !== null));
        }
        // Transient bounces (mailbox full, out of office) are retried by Amazon: never suppress them.
        if ($permanent) {
            $addresses->each(fn ($email) => $this->suppress($email, EmailSuppression::REASON_BOUNCE, 'bounced', $recipient));
        }
    }

    private function complaint(?EmailCampaignRecipient $recipient, array $event, Carbon $at): void
    {
        $addresses = collect($event['complaint']['complainedRecipients'] ?? [])->pluck('emailAddress')->filter()
            ->whenEmpty(fn ($collection) => $collection->push($recipient?->email))
            ->filter()->map(fn ($email) => mb_strtolower($this->bareAddress($email)))->unique();

        $recipient?->update(['status' => 'complained', 'complained_at' => $recipient->complained_at ?? $at]);
        $addresses->each(fn ($email) => $this->suppress($email, EmailSuppression::REASON_COMPLAINT, 'complained', $recipient));
    }

    private function fail(?EmailCampaignRecipient $recipient, array $event, string $type, Carbon $at): void
    {
        $reason = $event['reject']['reason'] ?? $event['failure']['errorMessage'] ?? $type;
        $recipient?->update(['status' => 'failed', 'failed_at' => $recipient->failed_at ?? $at, 'error_message' => mb_substr('SES '.$type.': '.$reason, 0, 2000)]);
    }

    /** Address-level suppression + contact status. A complaint upgrades an existing entry. */
    private function suppress(string $email, string $reason, string $contactStatus, ?EmailCampaignRecipient $recipient): void
    {
        $existing = EmailSuppression::where('email', $email)->first();
        if (! $existing) {
            EmailSuppression::create([
                'email' => $email,
                'reason' => $reason,
                'email_campaign_id' => $recipient?->email_campaign_id,
                'csv_data_id' => $recipient?->csv_data_id,
            ]);
        } elseif ($reason === EmailSuppression::REASON_COMPLAINT && $existing->reason !== EmailSuppression::REASON_COMPLAINT) {
            // A complaint is the strongest signal; otherwise the first reason is kept.
            $existing->update(['reason' => $reason, 'email_campaign_id' => $recipient?->email_campaign_id ?? $existing->email_campaign_id]);
        }

        CSVData::whereRaw('LOWER(email) = ?', [$email])
            ->where('email_marketing_status', '!=', 'complained')
            ->update(['email_marketing_status' => $contactStatus, 'email_marketing_status_updated_at' => now()]);
    }

    /** "Name <a@b.com>" -> "a@b.com" */
    private function bareAddress(string $value): string
    {
        return preg_match('/<([^>]+)>/', $value, $match) ? trim($match[1]) : trim($value);
    }
}
