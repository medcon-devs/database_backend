<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Concerns\EmailApiResponses;
use App\Http\Controllers\Controller;
use App\Models\EmailEvent;
use Aws\Exception\AwsException;
use Aws\SesV2\SesV2Client;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Read-only Amazon SES account status for the "Sending setup" tab. */
class EmailStatusController extends Controller
{
    use EmailApiResponses;

    private const CACHE_KEY = 'email:ses-status';

    public function show(Request $request)
    {
        if ($request->boolean('refresh')) {
            Cache::forget(self::CACHE_KEY);
        }
        $ses = config('services.ses');
        if (empty($ses['key']) || empty($ses['secret'])) {
            return $this->ok($this->base(false) + ['error' => 'Amazon SES credentials are not configured.'], 'Email sending is not configured.');
        }

        try {
            $status = Cache::get(self::CACHE_KEY) ?? tap($this->fetch(app(SesV2Client::class)), fn ($value) => Cache::put(self::CACHE_KEY, $value, now()->addMinutes(5)));
        } catch (AwsException $exception) {
            return $this->ok($this->base(false) + ['error' => $exception->getAwsErrorCode().': '.$exception->getAwsErrorMessage()], 'Amazon SES could not be reached.');
        }

        $status['webhook_last_event_at'] = optional(EmailEvent::max('created_at'), fn ($value) => \Illuminate\Support\Carbon::parse($value)->toIso8601String());

        return $this->ok($status, 'Email sending status retrieved successfully.');
    }

    private function fetch(SesV2Client $client): array
    {
        $account = $client->getAccount();
        $identities = [];
        foreach (config('email_marketing.allowed_from_domains', []) as $domain) {
            try {
                $identity = $client->getEmailIdentity(['EmailIdentity' => $domain]);
                $identities[] = [
                    'identity' => $domain,
                    'type' => 'domain',
                    'verified' => (bool) $identity['VerifiedForSendingStatus'],
                    'dkim_status' => $identity['DkimAttributes']['Status'] ?? null,
                    'mail_from_status' => $identity['MailFromAttributes']['MailFromDomainStatus'] ?? null,
                ];
            } catch (AwsException) {
                $identities[] = ['identity' => $domain, 'type' => 'domain', 'verified' => false, 'dkim_status' => null, 'mail_from_status' => null];
            }
        }

        return array_merge($this->base(true), [
            'mode' => $account['ProductionAccessEnabled'] ? 'production' : 'sandbox',
            'sending_enabled' => (bool) $account['SendingEnabled'],
            'enforcement_status' => $account['EnforcementStatus'] ?? null,
            'daily_quota' => (int) ($account['SendQuota']['Max24HourSend'] ?? 0),
            'sent_last_24h' => (int) ($account['SendQuota']['SentLast24Hours'] ?? 0),
            'max_send_rate' => (float) ($account['SendQuota']['MaxSendRate'] ?? 0),
            'identities' => $identities,
        ]);
    }

    private function base(bool $configured): array
    {
        return [
            'configured' => $configured,
            'mode' => 'sandbox',
            'region' => config('services.ses.region'),
            'configuration_set' => config('email_marketing.configuration_set'),
            'sender' => [
                'from_name' => config('email_marketing.from_name'),
                'from_email' => config('email_marketing.from_email'),
                'reply_to' => config('email_marketing.reply_to'),
            ],
            'daily_quota' => null,
            'sent_last_24h' => null,
            'max_send_rate' => null,
            'app_send_rate' => (int) config('email_marketing.max_send_rate'),
            'app_daily_cap' => (int) config('email_marketing.daily_cap') ?: null,
            'identities' => [],
            'webhook_last_event_at' => null,
        ];
    }
}
