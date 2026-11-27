<?php

namespace Tests\Feature;

use App\Models\Passkey;
use App\Models\User;
use App\Services\ReauthService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class ReauthTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        config(['webauthn.enforce' => true]); // the rest of the test suite runs with enforcement off (phpunit.xml)
        $this->user = User::factory()->create(['access_type' => 'FULL']);
        $this->token = JWTAuth::fromUser($this->user);
        app(ReauthService::class)->clear($this->user);
    }

    protected function tearDown(): void
    {
        app(ReauthService::class)->clear($this->user);
        parent::tearDown();
    }

    private function api(string $method, string $uri, array $data = [])
    {
        return $this->withToken($this->token)->json($method, $uri, $data);
    }

    private function addPasskey(): Passkey
    {
        return Passkey::create(['user_id' => $this->user->id, 'credential_id' => \ParagonIE\ConstantTime\Base64UrlSafe::encodeUnpadded(random_bytes(16)), 'public_key' => base64_encode('x'), 'user_handle' => 'user-'.$this->user->id, 'aaguid' => '00000000-0000-0000-0000-000000000000', 'transports' => []]);
    }

    public function test_status_starts_unregistered_and_unverified(): void
    {
        $this->api('GET', '/api/reauth/status')->assertOk()->assertJsonPath('data.registered', false)->assertJsonPath('data.verified', false)->assertJsonPath('data.minutes', 5);
    }

    public function test_registration_options_ask_for_the_laptop_itself_with_user_verification(): void
    {
        $data = $this->api('POST', '/api/reauth/register/options')->assertOk()->json('data');
        $this->assertSame('platform', $data['authenticatorSelection']['authenticatorAttachment']);
        $this->assertSame('required', $data['authenticatorSelection']['userVerification']);
        $this->assertSame(config('webauthn.rp_id'), $data['rp']['id']);
        $this->assertNotEmpty($data['challenge']);
    }

    public function test_verifying_needs_a_registered_device_and_issues_a_challenge_after(): void
    {
        $this->api('POST', '/api/reauth/verify/options')->assertStatus(423)->assertJsonPath('code', 'REAUTH_ENROLL_REQUIRED');
        $this->addPasskey();
        $data = $this->api('POST', '/api/reauth/verify/options')->assertOk()->json('data');
        $this->assertSame('required', $data['userVerification']);
        $this->assertCount(1, $data['allowCredentials']);
    }

    public function test_a_wrong_answer_is_rejected_and_two_failures_sign_the_user_out(): void
    {
        $this->addPasskey();
        $this->api('POST', '/api/reauth/verify/options')->assertOk();
        $this->api('POST', '/api/reauth/verify', ['credential' => ['id' => 'x', 'type' => 'public-key', 'rawId' => 'eA', 'response' => []]])
            ->assertStatus(422)->assertJsonPath('code', 'REAUTH_FAILED')->assertJsonPath('attempts_left', 1);
        $this->assertFalse(app(ReauthService::class)->isFresh($this->user));

        $this->api('POST', '/api/reauth/fail')->assertStatus(401)->assertJsonPath('code', 'REAUTH_LOCKOUT');
        $this->app['auth']->forgetGuards();
        $this->api('GET', '/api/reauth/status')->assertUnauthorized(); // the token no longer works
    }

    public function test_a_success_resets_the_failure_counter(): void
    {
        $service = app(ReauthService::class);
        $this->assertSame(1, $service->recordFailure($this->user));
        $until = $service->markVerified($this->user);
        $this->assertGreaterThan(time() + 240, $until);
        $this->assertSame(1, $service->recordFailure($this->user)); // counting started again from zero
    }

    public function test_the_middleware_blocks_until_the_user_is_registered_and_freshly_verified(): void
    {
        config(['webauthn.protected_paths' => ['_reauth-probe']]);
        Route::middleware(['api', 'auth:api', 'reauth'])->get('/api/_reauth-probe', fn () => response()->json(['ok' => true]));

        $this->api('GET', '/api/_reauth-probe')->assertStatus(423)->assertJsonPath('code', 'REAUTH_ENROLL_REQUIRED');
        $this->addPasskey();
        $this->api('GET', '/api/_reauth-probe')->assertStatus(423)->assertJsonPath('code', 'REAUTH_REQUIRED');

        $service = app(ReauthService::class);
        $service->markVerified($this->user);
        $this->api('GET', '/api/_reauth-probe')->assertOk();

        Cache::put("reauth:verified:{$this->user->id}", time() - 1, 60); // the five minutes ran out
        $this->api('GET', '/api/_reauth-probe')->assertStatus(423)->assertJsonPath('code', 'REAUTH_REQUIRED');

        config(['webauthn.enforce' => false]);
        $this->api('GET', '/api/_reauth-probe')->assertOk();
    }

    public function test_only_the_protected_contacts_paths_are_locked(): void
    {
        $this->addPasskey(); // registered but not verified
        $this->api('POST', '/api/query-row', ['id' => 1])->assertStatus(423)->assertJsonPath('code', 'REAUTH_REQUIRED');
        $this->api('GET', '/api/contacts/export')->assertStatus(423);
        $this->api('GET', '/api/countries')->assertOk();      // not a contacts path
        $this->api('GET', '/api/reauth/status')->assertOk();  // the verification itself stays reachable
    }

    public function test_a_passkey_can_only_be_removed_by_its_owner(): void
    {
        $key = $this->addPasskey();
        $other = Passkey::create(['user_id' => User::factory()->create()->id, 'credential_id' => \ParagonIE\ConstantTime\Base64UrlSafe::encodeUnpadded(random_bytes(16)), 'public_key' => 'x', 'user_handle' => 'u', 'transports' => []]);
        $this->api('DELETE', "/api/reauth/passkeys/{$other->id}")->assertNotFound();
        $this->api('DELETE', "/api/reauth/passkeys/{$key->id}")->assertOk();
    }
}
