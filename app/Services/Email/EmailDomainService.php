<?php

namespace App\Services\Email;

use App\Models\EmailDomain;
use App\Models\EmailSenderProfile;
use Aws\Exception\AwsException;
use Aws\SesV2\SesV2Client;
use Illuminate\Validation\ValidationException;

/** Registers sending domains in Amazon SES (Easy DKIM) and keeps their verification status. */
class EmailDomainService
{
    public function __construct(private SesV2Client $ses) {}

    public function add(string $domain, ?int $userId): EmailDomain
    {
        $domain = $this->normalize($domain);
        if (EmailDomain::where('domain', $domain)->exists()) {
            throw ValidationException::withMessages(['domain' => 'This domain is already added.']);
        }

        try {
            $identity = $this->ses->createEmailIdentity(['EmailIdentity' => $domain]);
        } catch (AwsException $exception) {
            // The identity may already exist in SES (created by hand): adopt it instead of failing.
            if ($exception->getAwsErrorCode() !== 'AlreadyExistsException') {
                throw $this->failure($exception);
            }
            $identity = null;
        }

        $record = EmailDomain::create([
            'domain' => $domain,
            'status' => EmailDomain::STATUS_PENDING,
            'dkim_status' => $identity['DkimAttributes']['Status'] ?? null,
            'dkim_tokens' => $identity['DkimAttributes']['Tokens'] ?? null,
            'created_by' => $userId,
        ]);

        return $this->refresh($record);
    }

    /** Asks SES for the current verification state. */
    public function refresh(EmailDomain $domain): EmailDomain
    {
        try {
            $identity = $this->ses->getEmailIdentity(['EmailIdentity' => $domain->domain]);
        } catch (AwsException $exception) {
            if ($exception->getAwsErrorCode() === 'NotFoundException') {
                $domain->update(['status' => EmailDomain::STATUS_FAILED, 'last_checked_at' => now()]);

                return $domain;
            }
            throw $this->failure($exception);
        }

        $dkim = (string) ($identity['DkimAttributes']['Status'] ?? '');
        $verified = (bool) ($identity['VerifiedForSendingStatus'] ?? false);
        $status = match (true) {
            $verified => EmailDomain::STATUS_VERIFIED,
            in_array($dkim, ['FAILED', 'TEMPORARY_FAILURE'], true) => EmailDomain::STATUS_FAILED,
            default => EmailDomain::STATUS_PENDING,
        };
        $domain->update([
            'status' => $status,
            'dkim_status' => $dkim ?: null,
            'dkim_tokens' => $identity['DkimAttributes']['Tokens'] ?? $domain->dkim_tokens,
            'last_checked_at' => now(),
            'verified_at' => $verified ? ($domain->verified_at ?? now()) : null,
        ]);

        return $domain->refresh();
    }

    /** Removes the domain here and in SES. Refused while a campaign was sent from one of its profiles. */
    public function remove(EmailDomain $domain): void
    {
        $used = EmailSenderProfile::where('domain_id', $domain->id)->whereHas('campaigns')->exists();
        if ($used) {
            throw ValidationException::withMessages(['domain' => 'Campaigns use this domain. Move them to another sender profile first.']);
        }
        try {
            $this->ses->deleteEmailIdentity(['EmailIdentity' => $domain->domain]);
        } catch (AwsException $exception) {
            if ($exception->getAwsErrorCode() !== 'NotFoundException') {
                throw $this->failure($exception);
            }
        }
        $domain->delete(); // sender profiles go with it (cascade)
    }

    /**
     * DNS records the domain owner must add. DKIM (3 CNAMEs) is required; DMARC is strongly recommended.
     *
     * @return list<array{type: string, name: string, value: string, purpose: string, required: bool}>
     */
    public function dnsRecords(EmailDomain $domain): array
    {
        $records = [];
        foreach ($domain->dkim_tokens ?? [] as $token) {
            $records[] = [
                'type' => 'CNAME',
                'name' => $token.'._domainkey.'.$domain->domain,
                'value' => $token.'.dkim.amazonses.com',
                'purpose' => 'DKIM (proves the email really comes from this domain)',
                'required' => true,
            ];
        }
        $records[] = [
            'type' => 'TXT',
            'name' => '_dmarc.'.$domain->domain,
            'value' => 'v=DMARC1; p=none;',
            'purpose' => 'DMARC (tells receivers how to treat unauthenticated mail). Skip if the domain already has one.',
            'required' => false,
        ];

        return $records;
    }

    public function normalize(string $domain): string
    {
        return mb_strtolower(trim($domain));
    }

    private function failure(AwsException $exception): ValidationException
    {
        return ValidationException::withMessages(['domain' => 'Amazon SES: '.($exception->getAwsErrorMessage() ?: $exception->getMessage())]);
    }
}
