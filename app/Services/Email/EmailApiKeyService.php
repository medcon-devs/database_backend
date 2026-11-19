<?php

namespace App\Services\Email;

use App\Models\EmailApiKey;
use App\Models\EmailDomain;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmailApiKeyService
{
    public const PREFIX = 'mk_';

    /**
     * Creates a key and returns it together with the plain text key. The plain text exists only in
     * this return value: it is never stored and cannot be shown again.
     *
     * @param  array{name: string, domain_ids: list<int>, per_minute_limit?: int, daily_limit?: int, expires_at?: mixed}  $input
     * @return array{0: EmailApiKey, 1: string}
     */
    public function create(array $input, ?int $userId): array
    {
        $this->assertVerifiedDomains($input['domain_ids']);
        $plain = self::PREFIX.Str::random(40);

        $key = DB::transaction(function () use ($input, $plain, $userId) {
            $key = EmailApiKey::create([
                'name' => $input['name'],
                'key_prefix' => substr($plain, 0, 10),
                'key_hash' => EmailApiKey::hash($plain),
                'per_minute_limit' => $input['per_minute_limit'] ?? 120,
                'daily_limit' => $input['daily_limit'] ?? 5000,
                'expires_at' => $input['expires_at'] ?? null,
                'created_by' => $userId,
            ]);
            $key->domains()->sync($input['domain_ids']);

            return $key;
        });

        return [$key->load('domains'), $plain];
    }

    public function update(EmailApiKey $key, array $input): EmailApiKey
    {
        if ($key->isRevoked()) {
            throw ValidationException::withMessages(['key' => 'A revoked key cannot be changed.']);
        }
        DB::transaction(function () use ($key, $input) {
            $key->update(collect($input)->only(['name', 'per_minute_limit', 'daily_limit', 'expires_at'])->all());
            if (isset($input['domain_ids'])) {
                $this->assertVerifiedDomains($input['domain_ids']);
                $key->domains()->sync($input['domain_ids']);
            }
        });

        return $key->refresh()->load('domains');
    }

    /** A revoked key stops working immediately and cannot be restored. */
    public function revoke(EmailApiKey $key): EmailApiKey
    {
        if (! $key->isRevoked()) {
            $key->update(['revoked_at' => now()]);
        }

        return $key;
    }

    /** Finds the key behind a plain text key, or null when unknown, revoked or expired. */
    public function authenticate(string $plain): ?EmailApiKey
    {
        if (! str_starts_with($plain, self::PREFIX) || strlen($plain) > 100) {
            return null;
        }
        $key = EmailApiKey::where('key_hash', EmailApiKey::hash($plain))->first();

        return $key && $key->isActive() ? $key : null;
    }

    /** @param  list<int>  $domainIds */
    private function assertVerifiedDomains(array $domainIds): void
    {
        $ids = array_values(array_unique($domainIds));
        $verified = EmailDomain::whereIn('id', $ids)->where('status', EmailDomain::STATUS_VERIFIED)->count();
        if ($ids === [] || $verified !== count($ids)) {
            throw ValidationException::withMessages(['domain_ids' => 'Choose at least one domain, and only verified domains.']);
        }
    }
}
