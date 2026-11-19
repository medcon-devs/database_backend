<?php

namespace Tests\Feature\Email;

use App\Models\EmailApiKey;
use App\Models\EmailDomain;
use App\Models\EmailSenderProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** API keys for other systems: creation, one-time reveal, authentication, limits, revocation. */
class EmailApiKeysTest extends TestCase
{
    use DatabaseTransactions;

    private string $token;

    private EmailDomain $domain;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('email-api-key-failures:127.0.0.1');
        $this->token = JWTAuth::fromUser(User::factory()->create(['access_type' => 'FULL']));
        $this->domain = EmailDomain::create(['domain' => 'gea-cme.com', 'status' => 'verified', 'verified_at' => now()]);
        EmailSenderProfile::create(['domain_id' => $this->domain->id, 'name' => 'GEA', 'from_name' => 'GEA CME', 'from_email' => 'cme@gea-cme.com']);
    }

    private function api(string $method, string $uri, array $data = [])
    {
        return $this->withToken($this->token)->json($method, '/api/email/'.$uri, $data);
    }

    private function newKey(array $extra = []): array
    {
        $response = $this->api('POST', 'api-keys', array_merge(['name' => 'Website', 'domain_ids' => [$this->domain->id]], $extra))->assertCreated();

        return [$response->json('data.id'), $response->json('data.key')];
    }

    private function ping(?string $key)
    {
        return $this->withHeaders($key ? ['Authorization' => 'Bearer '.$key] : [])->getJson('/api/v1/transactional/ping');
    }

    public function test_the_full_key_is_shown_once_and_only_its_hash_is_stored(): void
    {
        $created = $this->api('POST', 'api-keys', ['name' => 'Website', 'domain_ids' => [$this->domain->id]])->assertCreated();
        $plain = $created->json('data.key');

        $this->assertStringStartsWith('mk_', $plain);
        $this->assertSame(substr($plain, 0, 10), $created->json('data.key_prefix'));
        $stored = EmailApiKey::findOrFail($created->json('data.id'));
        $this->assertSame(hash('sha256', $plain), $stored->key_hash);
        $this->assertStringNotContainsString($plain, json_encode($stored->getAttributes()));

        $list = $this->api('GET', 'api-keys')->assertOk();
        $this->assertStringNotContainsString($plain, $list->getContent());
        $this->assertArrayNotHasKey('key', $list->json('data.0'));
    }

    public function test_a_valid_key_authenticates_and_sees_only_its_domains(): void
    {
        [, $key] = $this->newKey();
        EmailDomain::create(['domain' => 'other.com', 'status' => 'verified']);

        $this->ping($key)->assertOk()
            ->assertJsonPath('data.domains', ['gea-cme.com'])
            ->assertJsonPath('data.senders.0.from_email', 'cme@gea-cme.com')
            ->assertJsonPath('data.limits.per_minute', 120);
        $this->assertNotNull(EmailApiKey::where('key_hash', hash('sha256', $key))->value('last_used_at'));
    }

    public function test_missing_wrong_revoked_and_expired_keys_are_rejected(): void
    {
        $this->ping(null)->assertStatus(401)->assertJsonPath('code', 'INVALID_API_KEY');
        $this->ping('mk_'.str_repeat('x', 40))->assertStatus(401);
        $this->ping('not-a-key')->assertStatus(401);

        [$id, $key] = $this->newKey();
        $this->ping($key)->assertOk();
        $this->api('POST', "api-keys/{$id}/revoke")->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->ping($key)->assertStatus(401);

        [$id2, $key2] = $this->newKey();
        EmailApiKey::whereKey($id2)->update(['expires_at' => now()->subMinute()]);
        $this->ping($key2)->assertStatus(401);
    }

    public function test_per_minute_limit_blocks_a_busy_key_and_repeated_wrong_keys_are_throttled(): void
    {
        [, $key] = $this->newKey(['per_minute_limit' => 2]);
        $this->ping($key)->assertOk();
        $this->ping($key)->assertOk();
        $this->ping($key)->assertStatus(429)->assertJsonPath('code', 'RATE_LIMITED')->assertHeader('Retry-After');

        for ($i = 0; $i < 20; $i++) {
            $this->ping('mk_'.str_repeat('y', 40))->assertStatus(401);
        }
        $this->ping('mk_'.str_repeat('y', 40))->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_ATTEMPTS');
        RateLimiter::clear('email-api-key-failures:127.0.0.1');
    }

    public function test_keys_need_at_least_one_verified_domain(): void
    {
        $pending = EmailDomain::create(['domain' => 'pending.com', 'status' => 'pending']);
        $this->api('POST', 'api-keys', ['name' => 'X', 'domain_ids' => []])->assertStatus(422);
        $this->api('POST', 'api-keys', ['name' => 'X', 'domain_ids' => [$pending->id]])->assertStatus(422);
        $this->api('POST', 'api-keys', ['name' => 'X', 'domain_ids' => [999999]])->assertStatus(422);
    }

    public function test_a_key_can_be_edited_but_not_once_revoked_and_only_revoked_keys_are_deleted(): void
    {
        [$id] = $this->newKey();
        $other = EmailDomain::create(['domain' => 'other.com', 'status' => 'verified']);

        $this->api('PATCH', "api-keys/{$id}", ['name' => 'Renamed', 'domain_ids' => [$this->domain->id, $other->id], 'daily_limit' => 100])->assertOk()
            ->assertJsonPath('data.name', 'Renamed')->assertJsonPath('data.daily_limit', 100)->assertJsonCount(2, 'data.domains');

        $this->api('DELETE', "api-keys/{$id}")->assertStatus(422);
        $this->api('POST', "api-keys/{$id}/revoke")->assertOk();
        $this->api('PATCH', "api-keys/{$id}", ['name' => 'Again'])->assertStatus(422);
        $this->api('DELETE', "api-keys/{$id}")->assertOk();
        $this->assertNull(EmailApiKey::find($id));
    }

    public function test_managing_keys_needs_the_permission(): void
    {
        $user = User::factory()->create(['access_type' => 'R']);
        $this->withToken(JWTAuth::fromUser($user))->getJson('/api/email/api-keys')->assertForbidden();
    }
}
