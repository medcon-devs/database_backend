<?php

namespace Tests\Feature\Email;

use App\Models\EmailDomain;
use App\Models\EmailSenderProfile;
use App\Models\User;
use Aws\SesV2\SesV2Client;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Sending domains (Amazon SES identities), sender profiles and choosing one for a campaign. */
class EmailDomainsTest extends TestCase
{
    use DatabaseTransactions;

    private string $token;

    private $ses;

    protected function setUp(): void
    {
        parent::setUp();
        config(['email_marketing.from_email' => 'no-reply@medcon-me.com', 'email_marketing.reply_to' => 'info@medcon-me.com']);
        $this->token = JWTAuth::fromUser(User::factory()->create(['access_type' => 'FULL']));
        $this->ses = Mockery::mock(SesV2Client::class);
        $this->app->instance(SesV2Client::class, $this->ses);
    }

    private function api(string $method, string $uri, array $data = [])
    {
        return $this->withToken($this->token)->json($method, '/api/email/'.$uri, $data);
    }

    private function identity(bool $verified, string $dkim = 'SUCCESS'): array
    {
        return ['VerifiedForSendingStatus' => $verified, 'DkimAttributes' => ['Status' => $dkim, 'Tokens' => ['aaa', 'bbb', 'ccc']]];
    }

    private function verifiedDomain(string $name = 'gea-cme.com'): EmailDomain
    {
        return EmailDomain::create(['domain' => $name, 'status' => 'verified', 'verified_at' => now()]);
    }

    public function test_adding_a_domain_returns_the_dns_records_and_starts_pending(): void
    {
        $this->ses->shouldReceive('createEmailIdentity')->once()->with(['EmailIdentity' => 'medcon.ae'])->andReturn($this->identity(false, 'PENDING'));
        $this->ses->shouldReceive('getEmailIdentity')->once()->andReturn($this->identity(false, 'PENDING'));

        $response = $this->api('POST', 'domains', ['domain' => ' Medcon.AE '])->assertCreated();

        $response->assertJsonPath('data.domain', 'medcon.ae')->assertJsonPath('data.status', 'pending');
        $records = $response->json('data.dns_records');
        $this->assertCount(4, $records); // 3 DKIM CNAMEs + DMARC
        $this->assertSame('aaa._domainkey.medcon.ae', $records[0]['name']);
        $this->assertSame('aaa.dkim.amazonses.com', $records[0]['value']);
    }

    public function test_refresh_marks_the_domain_verified_and_hides_the_records(): void
    {
        $domain = EmailDomain::create(['domain' => 'new-client.com', 'status' => 'pending', 'dkim_tokens' => ['aaa']]);
        $this->ses->shouldReceive('getEmailIdentity')->once()->andReturn($this->identity(true));

        $this->api('POST', "domains/{$domain->id}/refresh")->assertOk()
            ->assertJsonPath('data.status', 'verified')->assertJsonPath('data.dns_records', []);
        $this->assertNotNull($domain->fresh()->verified_at);
    }

    public function test_invalid_and_duplicate_domains_are_rejected(): void
    {
        $this->api('POST', 'domains', ['domain' => 'https://medcon.ae'])->assertStatus(422);
        $this->api('POST', 'domains', ['domain' => 'user@medcon.ae'])->assertStatus(422);
        $this->api('POST', 'domains', ['domain' => 'medcon-me.com'])->assertStatus(422); // already seeded
    }

    public function test_sender_profile_address_is_built_from_the_domain(): void
    {
        $domain = $this->verifiedDomain();

        $this->api('POST', 'sender-profiles', ['domain_id' => $domain->id, 'name' => 'GEA', 'from_name' => 'GEA CME', 'local_part' => 'CME', 'reply_to' => 'info@gea-cme.com'])
            ->assertCreated()->assertJsonPath('data.from_email', 'cme@gea-cme.com')->assertJsonPath('data.usable', true)->assertJsonPath('data.is_default', false);

        $this->api('POST', 'sender-profiles', ['domain_id' => $domain->id, 'name' => 'Again', 'from_name' => 'X', 'local_part' => 'cme'])->assertStatus(422);
        $this->api('POST', 'sender-profiles', ['domain_id' => $domain->id, 'name' => 'Bad', 'from_name' => 'X', 'local_part' => 'a@b'])->assertStatus(422);
    }

    public function test_the_default_profile_can_be_changed_but_not_deleted(): void
    {
        $domain = $this->verifiedDomain();
        $profile = EmailSenderProfile::create(['domain_id' => $domain->id, 'name' => 'GEA', 'from_name' => 'GEA', 'from_email' => 'cme@gea-cme.com']);
        $old = EmailSenderProfile::where('is_default', true)->firstOrFail();

        $this->api('DELETE', "sender-profiles/{$old->id}")->assertStatus(422);
        $this->api('POST', "sender-profiles/{$profile->id}/default")->assertOk()->assertJsonPath('data.is_default', true);
        $this->assertFalse($old->fresh()->is_default);
        $this->api('DELETE', "sender-profiles/{$old->id}")->assertOk();
    }

    public function test_a_campaign_uses_the_chosen_profile_and_cannot_use_an_unverified_domain(): void
    {
        $domain = $this->verifiedDomain();
        $profile = EmailSenderProfile::create(['domain_id' => $domain->id, 'name' => 'GEA', 'from_name' => 'GEA CME', 'from_email' => 'cme@gea-cme.com', 'reply_to' => 'help@gea-cme.com']);

        $campaign = $this->api('POST', 'campaigns', ['name' => 'C1', 'sender_profile_id' => $profile->id, 'from_email' => 'evil@elsewhere.com'])->assertCreated();
        $campaign->assertJsonPath('data.from_email', 'cme@gea-cme.com')->assertJsonPath('data.reply_to', 'help@gea-cme.com')
            ->assertJsonPath('data.from_name', 'GEA CME')->assertJsonPath('data.sender_profile_id', $profile->id);
        $id = $campaign->json('data.id');

        // Switching back to the default profile changes the address and the display name.
        $default = EmailSenderProfile::where('is_default', true)->firstOrFail();
        $this->api('PATCH', "campaigns/{$id}", ['sender_profile_id' => $default->id])->assertOk()
            ->assertJsonPath('data.from_email', 'no-reply@medcon-me.com')->assertJsonPath('data.from_name', $default->from_name);

        $pending = EmailDomain::create(['domain' => 'pending.com', 'status' => 'pending']);
        $unverified = EmailSenderProfile::create(['domain_id' => $pending->id, 'name' => 'P', 'from_name' => 'P', 'from_email' => 'a@pending.com']);
        $this->api('PATCH', "campaigns/{$id}", ['sender_profile_id' => $unverified->id])->assertStatus(422);
    }

    public function test_a_campaign_without_a_profile_uses_the_default_one_and_duplicates_keep_the_profile(): void
    {
        $domain = $this->verifiedDomain();
        $profile = EmailSenderProfile::create(['domain_id' => $domain->id, 'name' => 'GEA', 'from_name' => 'GEA CME', 'from_email' => 'cme@gea-cme.com']);

        $plain = $this->api('POST', 'campaigns', ['name' => 'Plain'])->assertCreated();
        $plain->assertJsonPath('data.from_email', 'no-reply@medcon-me.com');

        $source = $this->api('POST', 'campaigns', ['name' => 'Src', 'sender_profile_id' => $profile->id])->json('data.id');
        $this->api('POST', "campaigns/{$source}/clone")->assertCreated()
            ->assertJsonPath('data.from_email', 'cme@gea-cme.com')->assertJsonPath('data.sender_profile_id', $profile->id);
    }

    public function test_a_domain_used_by_campaigns_cannot_be_removed(): void
    {
        $domain = $this->verifiedDomain();
        $profile = EmailSenderProfile::create(['domain_id' => $domain->id, 'name' => 'GEA', 'from_name' => 'GEA', 'from_email' => 'cme@gea-cme.com']);
        $this->api('POST', 'campaigns', ['name' => 'Uses it', 'sender_profile_id' => $profile->id])->assertCreated();

        $this->api('DELETE', "domains/{$domain->id}")->assertStatus(422);

        // An unused domain is removed here and in SES.
        $free = EmailDomain::create(['domain' => 'unused.com', 'status' => 'pending']);
        $this->ses->shouldReceive('deleteEmailIdentity')->once()->with(['EmailIdentity' => 'unused.com'])->andReturn([]);
        $this->api('DELETE', "domains/{$free->id}")->assertOk();
        $this->assertNull(EmailDomain::find($free->id));
    }
}
