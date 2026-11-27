<?php

namespace App\Services;

use App\Models\Passkey;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Uid\Uuid;
use Webauthn\AttestationStatement\AttestationObjectLoader;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialLoader;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialSource;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * Passkey (Touch ID / laptop password) registration and verification, plus the server-side
 * "verified until" clock and the failed-attempt counter shared by every open tab of a user.
 */
class ReauthService
{
    private const CHALLENGE_TTL = 300; // seconds to answer the prompt

    // ES256 and RS256 cover Touch ID, Windows Hello and Android.
    private const ALGORITHMS = [-7, -257];

    /* ---------- clock + failures ---------- */

    public function verifiedUntil(User $user): ?int
    {
        $until = Cache::get($this->key('verified', $user));

        return is_int($until) && $until > time() ? $until : null;
    }

    public function isFresh(User $user): bool
    {
        return $this->verifiedUntil($user) !== null;
    }

    public function markVerified(User $user): int
    {
        $until = time() + config('webauthn.reauth_minutes') * 60;
        Cache::put($this->key('verified', $user), $until, now()->addMinutes(config('webauthn.reauth_minutes') + 1));
        Cache::forget($this->key('failures', $user));

        return $until;
    }

    public function clear(User $user): void
    {
        foreach (['verified', 'failures', 'create', 'request'] as $part) {
            Cache::forget($this->key($part, $user));
        }
    }

    /** Counts a failed attempt and returns how many are left before the user is logged out. */
    public function recordFailure(User $user): int
    {
        $count = (int) Cache::get($this->key('failures', $user), 0) + 1;
        Cache::put($this->key('failures', $user), $count, now()->addMinutes(30));

        return max(0, config('webauthn.max_failures') - $count);
    }

    public function hasPasskey(User $user): bool
    {
        return Passkey::where('user_id', $user->id)->exists();
    }

    /* ---------- registration ---------- */

    public function creationOptions(User $user): array
    {
        $options = PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create(config('webauthn.rp_name'), config('webauthn.rp_id')),
            PublicKeyCredentialUserEntity::create($this->userName($user), $this->userHandle($user), $this->userName($user)),
            random_bytes(32),
            array_map(fn (int $alg) => PublicKeyCredentialParameters::createPk($alg), self::ALGORITHMS),
            AuthenticatorSelectionCriteria::create(
                AuthenticatorSelectionCriteria::AUTHENTICATOR_ATTACHMENT_PLATFORM, // the laptop itself, not a USB key
                AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_DISCOURAGED,
            ),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            Passkey::where('user_id', $user->id)->pluck('credential_id')
                ->map(fn ($id) => PublicKeyCredentialDescriptor::create('public-key', Base64UrlSafe::decodeNoPadding($id)))->all(),
            60000,
        );
        Cache::put($this->key('create', $user), json_encode($options), self::CHALLENGE_TTL);

        return json_decode(json_encode($options), true);
    }

    public function register(User $user, array $credential, ?string $name): Passkey
    {
        $stored = Cache::pull($this->key('create', $user));
        if (! $stored) {
            throw new \RuntimeException('The registration request expired. Please try again.');
        }
        $options = PublicKeyCredentialCreationOptions::createFromString($stored);
        $loaded = $this->loader()->loadArray($credential);
        $response = $loaded->response;
        if (! $response instanceof AuthenticatorAttestationResponse) {
            throw new \RuntimeException('Unexpected response from the device.');
        }

        $factory = new CeremonyStepManagerFactory();
        $factory->setAttestationStatementSupportManager($this->supports());
        $validator = AuthenticatorAttestationResponseValidator::create(ceremonyStepManager: $factory->creationCeremony($this->secured()));
        $source = $validator->check($response, $options, config('webauthn.rp_id'));

        return Passkey::create([
            'user_id' => $user->id,
            'name' => $name ? Str::limit(trim($name), 100, '') : null,
            'credential_id' => Base64UrlSafe::encodeUnpadded($source->publicKeyCredentialId),
            'public_key' => base64_encode($source->credentialPublicKey),
            'counter' => $source->counter,
            'user_handle' => $source->userHandle,
            'aaguid' => (string) $source->aaguid,
            'transports' => $source->transports,
            'attestation_type' => $source->attestationType,
        ]);
    }

    /* ---------- verification ---------- */

    public function requestOptions(User $user): array
    {
        $options = PublicKeyCredentialRequestOptions::create(
            random_bytes(32),
            config('webauthn.rp_id'),
            Passkey::where('user_id', $user->id)->get()->map(fn (Passkey $key) => PublicKeyCredentialDescriptor::create('public-key', Base64UrlSafe::decodeNoPadding($key->credential_id), $key->transports ?? []))->all(),
            PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            60000,
        );
        Cache::put($this->key('request', $user), json_encode($options), self::CHALLENGE_TTL);

        return json_decode(json_encode($options), true);
    }

    /** Checks the device's answer. Returns the new "verified until" time, or throws when it is not valid. */
    public function verify(User $user, array $credential): int
    {
        $stored = Cache::pull($this->key('request', $user));
        if (! $stored) {
            throw new \RuntimeException('The verification request expired. Please try again.');
        }
        $options = PublicKeyCredentialRequestOptions::createFromString($stored);
        $loaded = $this->loader()->loadArray($credential);
        $response = $loaded->response;
        if (! $response instanceof AuthenticatorAssertionResponse) {
            throw new \RuntimeException('Unexpected response from the device.');
        }

        $passkey = Passkey::where('user_id', $user->id)->where('credential_id', Base64UrlSafe::encodeUnpadded($loaded->rawId))->first();
        if (! $passkey) {
            throw new \RuntimeException('This device is not registered for your account.');
        }

        $factory = new CeremonyStepManagerFactory();
        $validator = AuthenticatorAssertionResponseValidator::create(ceremonyStepManager: $factory->requestCeremony($this->secured()));
        $source = $validator->check($this->source($passkey), $response, $options, config('webauthn.rp_id'), $this->userHandle($user));

        $passkey->update(['counter' => $source->counter, 'last_used_at' => now()]);

        return $this->markVerified($user);
    }

    /* ---------- helpers ---------- */

    private function source(Passkey $passkey): PublicKeyCredentialSource
    {
        return PublicKeyCredentialSource::create(
            Base64UrlSafe::decodeNoPadding($passkey->credential_id),
            'public-key',
            $passkey->transports ?? [],
            $passkey->attestation_type,
            EmptyTrustPath::create(),
            Uuid::fromString($passkey->aaguid ?: '00000000-0000-0000-0000-000000000000'),
            base64_decode($passkey->public_key),
            $passkey->user_handle,
            $passkey->counter,
        );
    }

    private function supports(): AttestationStatementSupportManager
    {
        return AttestationStatementSupportManager::create([new NoneAttestationStatementSupport()]);
    }

    private function loader(): PublicKeyCredentialLoader
    {
        return PublicKeyCredentialLoader::create(AttestationObjectLoader::create($this->supports()));
    }

    /** Hosts allowed over plain http (development only). */
    private function secured(): array
    {
        return ['localhost'];
    }

    private function userHandle(User $user): string
    {
        return 'user-'.$user->id;
    }

    private function userName(User $user): string
    {
        return $user->email ?: 'user-'.$user->id;
    }

    private function key(string $part, User $user): string
    {
        return "reauth:{$part}:{$user->id}";
    }
}
