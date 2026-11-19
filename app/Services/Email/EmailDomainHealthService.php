<?php

namespace App\Services\Email;

use App\Models\EmailDomain;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Bounce/complaint rates per sending domain, and automatic pausing when they are too high. */
class EmailDomainHealthService
{
    /** @return array{sent: int, bounced: int, complained: int, bounce_rate: float, complaint_rate: float, days: int} */
    public function stats(EmailDomain $domain, ?int $days = null): array
    {
        $days ??= (int) config('email_marketing.domain_health.days', 7);
        $since = now()->subDays($days);
        $like = '%@'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $domain->domain);

        $api = DB::table('email_transactional_messages')->where('domain_id', $domain->id)->where('sent_at', '>=', $since)
            ->selectRaw('COUNT(*) as sent, COUNT(bounced_at) as bounced, COUNT(complained_at) as complained')->first();
        $campaigns = DB::table('email_campaign_recipients as r')->join('email_campaigns as c', 'c.id', '=', 'r.email_campaign_id')
            ->where('c.from_email', 'like', $like)->where('r.sent_at', '>=', $since)
            ->selectRaw('COUNT(*) as sent, COUNT(r.bounced_at) as bounced, COUNT(r.complained_at) as complained')->first();

        $sent = (int) $api->sent + (int) $campaigns->sent;
        $bounced = (int) $api->bounced + (int) $campaigns->bounced;
        $complained = (int) $api->complained + (int) $campaigns->complained;

        return [
            'sent' => $sent, 'bounced' => $bounced, 'complained' => $complained,
            'bounce_rate' => $sent > 0 ? round($bounced / $sent * 100, 2) : 0.0,
            'complaint_rate' => $sent > 0 ? round($complained / $sent * 100, 3) : 0.0,
            'days' => $days,
        ];
    }

    /** Pauses the domain when its rates exceed the limits. Returns true when it was paused now. */
    public function check(EmailDomain $domain): bool
    {
        if ($domain->isPaused()) {
            return false;
        }
        $config = config('email_marketing.domain_health');
        $stats = $this->stats($domain);
        if ($stats['sent'] < (int) $config['min_sent']) {
            return false;
        }

        $reason = match (true) {
            $stats['complaint_rate'] > (float) $config['max_complaint_rate'] => "Complaint rate {$stats['complaint_rate']}% is above {$config['max_complaint_rate']}% (last {$stats['days']} days).",
            $stats['bounce_rate'] > (float) $config['max_bounce_rate'] => "Bounce rate {$stats['bounce_rate']}% is above {$config['max_bounce_rate']}% (last {$stats['days']} days).",
            default => null,
        };
        if ($reason === null) {
            return false;
        }
        $this->pause($domain, $reason, true);

        return true;
    }

    public function pause(EmailDomain $domain, string $reason, bool $automatic = false): void
    {
        $domain->update(['paused_at' => now(), 'pause_reason' => mb_substr($reason, 0, 255), 'paused_automatically' => $automatic]);
    }

    public function resume(EmailDomain $domain): void
    {
        $domain->update(['paused_at' => null, 'pause_reason' => null, 'paused_automatically' => false]);
    }

    public function checkAll(): int
    {
        return EmailDomain::where('status', EmailDomain::STATUS_VERIFIED)->whereNull('paused_at')->get()
            ->filter(fn (EmailDomain $domain) => $this->check($domain))->count();
    }

    /** True when the address belongs to a paused domain (used for campaigns). */
    public function isSenderPaused(string $fromEmail): bool
    {
        $name = mb_strtolower((string) substr(strrchr($fromEmail, '@') ?: '', 1));

        return $name !== '' && EmailDomain::where('domain', $name)->whereNotNull('paused_at')->exists();
    }
}
