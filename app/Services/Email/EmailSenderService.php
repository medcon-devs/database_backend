<?php

namespace App\Services\Email;

use App\Models\EmailSenderProfile;

/** Chooses which sender identity a campaign uses. */
class EmailSenderService
{
    /** A profile can be used only when its domain is verified in SES. */
    public function usable(?EmailSenderProfile $profile): bool
    {
        return $profile !== null && $profile->domain?->isVerified() === true;
    }

    public function default(): ?EmailSenderProfile
    {
        $profile = EmailSenderProfile::with('domain')->where('is_default', true)->first();

        return $this->usable($profile) ? $profile : null;
    }

    /**
     * Attributes stored on a campaign for the chosen profile (null = the default profile).
     * Falls back to the .env sender when no profile exists, so installs without profiles keep working.
     *
     * @return array{sender_profile_id: ?int, from_email: string, reply_to: ?string}
     */
    public function attributes(?int $profileId = null): array
    {
        $profile = $profileId
            ? EmailSenderProfile::with('domain')->find($profileId)
            : $this->default();

        if ($profile && $this->usable($profile)) {
            return [
                'sender_profile_id' => $profile->id,
                'from_email' => mb_strtolower($profile->from_email),
                'reply_to' => $profile->reply_to ?: null,
            ];
        }

        return [
            'sender_profile_id' => null,
            'from_email' => mb_strtolower(trim((string) config('email_marketing.from_email'))),
            'reply_to' => config('email_marketing.reply_to') ?: null,
        ];
    }

    /** Default display name for a profile (falls back to the .env name). */
    public function fromNameFor(?int $profileId): string
    {
        $profile = $profileId ? EmailSenderProfile::find($profileId) : $this->default();

        return $profile?->from_name ?: (string) config('email_marketing.from_name');
    }

    /** True when the address may be used as a sender right now. */
    public function allows(string $fromEmail): bool
    {
        $domain = mb_strtolower((string) substr(strrchr($fromEmail, '@') ?: '', 1));
        if ($domain === '') {
            return false;
        }
        if (\App\Models\EmailDomain::where('domain', $domain)->where('status', \App\Models\EmailDomain::STATUS_VERIFIED)->exists()) {
            return true;
        }

        return in_array($domain, array_map('mb_strtolower', config('email_marketing.allowed_from_domains', [])), true);
    }
}
