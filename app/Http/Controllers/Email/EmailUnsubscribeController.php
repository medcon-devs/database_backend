<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Concerns\EmailApiResponses;
use App\Http\Controllers\Controller;
use App\Models\CSVData;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailSuppression;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Public, unauthenticated. Used by the Next.js /unsubscribe page and by the
 * List-Unsubscribe one-click button (RFC 8058: POST "List-Unsubscribe=One-Click").
 * Only a masked address and the subscription state are ever returned.
 */
class EmailUnsubscribeController extends Controller
{
    use EmailApiResponses;

    public function show(string $token)
    {
        $recipient = $this->recipient($token);

        return $this->ok($this->state($recipient), 'Subscription status retrieved.');
    }

    public function update(Request $request, string $token)
    {
        $recipient = $this->recipient($token);
        // The one-click button sends no "action": it always means unsubscribe.
        $action = $request->input('action') === 'resubscribe' ? 'resubscribe' : 'unsubscribe';

        if ($action === 'resubscribe') {
            $blocking = EmailSuppression::where('email', mb_strtolower($recipient->email))
                ->whereIn('reason', [EmailSuppression::REASON_BOUNCE, EmailSuppression::REASON_COMPLAINT, EmailSuppression::REASON_MANUAL])
                ->exists();
            if ($blocking) {
                return $this->failure('EMAIL_RESUBSCRIBE_BLOCKED', 'This address cannot be subscribed again from this page.', 409);
            }
            DB::transaction(function () use ($recipient) {
                EmailSuppression::where('email', mb_strtolower($recipient->email))->where('reason', EmailSuppression::REASON_UNSUBSCRIBED)->delete();
                $this->contacts($recipient)->where('email_marketing_status', 'unsubscribed')
                    ->update(['email_marketing_status' => 'subscribed', 'email_marketing_status_updated_at' => now()]);
                // The unsubscribe was undone: the campaign report must not count it any more.
                if ($recipient->status === 'unsubscribed' || $recipient->unsubscribed_at !== null) {
                    $recipient->update(['status' => self::statusBeforeUnsubscribe($recipient), 'unsubscribed_at' => null]);
                }
            });

            return $this->ok($this->state($recipient->fresh()), 'You are subscribed again.');
        }

        DB::transaction(function () use ($recipient) {
            if (! in_array($recipient->status, ['bounced', 'complained'], true)) {
                $recipient->update(['status' => 'unsubscribed', 'unsubscribed_at' => $recipient->unsubscribed_at ?? now()]);
            }
            $this->contacts($recipient)->whereNotIn('email_marketing_status', ['bounced', 'complained'])
                ->update(['email_marketing_status' => 'unsubscribed', 'email_marketing_status_updated_at' => now()]);
            EmailSuppression::firstOrCreate(
                ['email' => mb_strtolower($recipient->email)],
                ['reason' => EmailSuppression::REASON_UNSUBSCRIBED, 'email_campaign_id' => $recipient->email_campaign_id, 'csv_data_id' => $recipient->csv_data_id]
            );
        });

        return $this->ok($this->state($recipient->fresh()), 'You have been unsubscribed.');
    }

    /** The furthest engagement reached before unsubscribing (timestamps are never cleared). */
    public static function statusBeforeUnsubscribe(EmailCampaignRecipient $recipient): string
    {
        return match (true) {
            $recipient->clicked_at !== null => 'clicked',
            $recipient->opened_at !== null => 'opened',
            $recipient->delivered_at !== null => 'delivered',
            $recipient->sent_at !== null => 'sent',
            default => 'pending',
        };
    }

    private function recipient(string $token): EmailCampaignRecipient
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{16,255}$/', $token) === 1, 404);

        return EmailCampaignRecipient::where('unsubscribe_token', $token)->firstOrFail();
    }

    private function contacts(EmailCampaignRecipient $recipient)
    {
        return CSVData::query()->where(function ($query) use ($recipient) {
            $query->whereRaw('LOWER(email) = ?', [mb_strtolower($recipient->email)]);
            if ($recipient->csv_data_id) {
                $query->orWhere('id', $recipient->csv_data_id);
            }
        });
    }

    private function state(EmailCampaignRecipient $recipient): array
    {
        $suppressed = EmailSuppression::where('email', mb_strtolower($recipient->email))->exists();

        return ['email_masked' => $this->mask($recipient->email), 'status' => $suppressed ? 'unsubscribed' : 'subscribed'];
    }

    /** a****d@g****.com */
    private function mask(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $hide = fn (string $part) => mb_strlen($part) <= 2
            ? mb_substr($part, 0, 1).'*'
            : mb_substr($part, 0, 1).str_repeat('*', min(mb_strlen($part) - 2, 6)).mb_substr($part, -1);
        $dot = strrpos($domain, '.');
        $domainMasked = $dot === false ? $hide($domain) : $hide(substr($domain, 0, $dot)).substr($domain, $dot);

        return $hide($local).'@'.$domainMasked;
    }
}
