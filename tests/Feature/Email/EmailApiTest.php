<?php

namespace Tests\Feature\Email;

use App\Models\CSVData;
use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailSuppression;
use App\Models\Tag;
use App\Models\User;
use App\Services\Email\EmailMessage;
use App\Services\Email\EmailTransport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Runs on the local database inside a transaction; no email ever leaves the machine. */
class EmailApiTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private string $token;

    /** @var list<EmailMessage> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'email_marketing.allowed_from_domains' => ['medcon-me.com'],
            'email_marketing.from_email' => 'no-reply@medcon-me.com',
            'email_marketing.from_name' => 'Medcon',
            'email_marketing.reply_to' => 'info@medcon-me.com',
            'email_marketing.unsubscribe.page_url' => 'https://database.example.test/unsubscribe',
        ]);
        $sent = &$this->sent;
        $this->app->instance(EmailTransport::class, new class($sent) implements EmailTransport
        {
            public function __construct(private array &$sent) {}

            public function send(EmailMessage $message): string
            {
                $this->sent[] = $message;

                return 'fake-'.count($this->sent);
            }

            public function sendBatch(array $messages): array
            {
                return array_map(fn (EmailMessage $message) => $this->send($message), $messages);
            }
        });
        $this->admin = User::factory()->create(['access_type' => 'FULL']);
        $this->token = JWTAuth::fromUser($this->admin);
    }

    private function contact(string $email, array $attributes = []): CSVData
    {
        return CSVData::withoutSyncingToSearch(fn () => CSVData::create(array_merge([
            'firstname' => 'Ahmad', 'lastname' => 'Hassan', 'email' => $email,
            'country' => 'UAE', 'speciality' => 'Cardiology', 'user_id' => $this->admin->id,
        ], $attributes)));
    }

    private function campaignPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'We are live',
            'subject' => 'We are live, {{name}}',
            'preheader' => 'Join the webinar now',
            'from_name' => 'Medcon',
            'from_email' => 'no-reply@medcon-me.com',
            'reply_to' => 'events@medcon-me.com',
            'html' => '<html><body><p>Dear Doctor. {{name}}</p><a href="{{link}}">Join</a></body></html>',
            'variables' => [
                'name' => ['source' => 'field', 'field' => 'firstname', 'fallback' => ''],
            ],
            'audience' => ['contact_ids' => [], 'tag_ids' => [], 'exclude_tag_ids' => []],
        ], $overrides);
    }

    public function test_variables_extract_returns_placeholders_and_fields(): void
    {
        $this->withToken($this->token)->postJson('/api/email/variables/extract', [
            'subject' => 'Hi {{name}}',
            'html' => '<p>{{name}} {{webinar_link}} {{unsubscribe_url}}</p>',
        ])->assertOk()
            ->assertJsonPath('data.placeholders', ['name', 'webinar_link'])
            ->assertJsonPath('data.contact_fields.0', ['key' => 'firstname', 'label' => 'First name']);
    }

    public function test_campaign_create_update_and_variable_errors(): void
    {
        $response = $this->withToken($this->token)->postJson('/api/email/campaigns', $this->campaignPayload())
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.placeholders', ['name', 'link'])
            ->assertJsonPath('data.variable_errors.link', 'Choose a value for {{link}}.')
            ->assertJsonPath('data.stats.sent', 0);
        $id = $response->json('data.id');

        $this->withToken($this->token)->patchJson("/api/email/campaigns/{$id}", [
            'variables' => [
                'name' => ['source' => 'field', 'field' => 'firstname', 'fallback' => ''],
                'link' => ['source' => 'text', 'value' => 'https://example.test/live'],
                'gone' => ['source' => 'text', 'value' => 'dropped because not in HTML'],
            ],
        ])->assertOk()
            ->assertJsonPath('data.variable_errors', [])
            ->assertJsonMissingPath('data.variables.gone');

        EmailCampaign::whereKey($id)->update(['status' => 'sending']);
        $this->withToken($this->token)->patchJson("/api/email/campaigns/{$id}", ['name' => 'x'])
            ->assertStatus(409)->assertJsonPath('code', 'EMAIL_CAMPAIGN_ALREADY_STARTED');
    }

    public function test_sender_and_reply_to_are_fixed_by_the_sending_setup(): void
    {
        $id = $this->withToken($this->token)->postJson('/api/email/campaigns', $this->campaignPayload(['from_email' => 'news@gmail.com', 'reply_to' => 'someone@gmail.com']))
            ->assertCreated()
            ->assertJsonPath('data.from_email', 'no-reply@medcon-me.com')
            ->assertJsonPath('data.reply_to', 'info@medcon-me.com')->json('data.id');

        $this->withToken($this->token)->patchJson("/api/email/campaigns/{$id}", ['from_email' => 'x@gmail.com', 'reply_to' => 'y@gmail.com', 'from_name' => 'Medcon Events'])
            ->assertOk()
            ->assertJsonPath('data.from_email', 'no-reply@medcon-me.com')
            ->assertJsonPath('data.reply_to', 'info@medcon-me.com')
            ->assertJsonPath('data.from_name', 'Medcon Events');
    }

    public function test_drafts_can_be_saved_while_still_incomplete(): void
    {
        $id = $this->withToken($this->token)->postJson('/api/email/campaigns', ['name' => 'Untitled campaign'])
            ->assertCreated()->assertJsonPath('data.subject', '')->assertJsonPath('data.html', '')->assertJsonPath('data.status', 'draft')->json('data.id');

        $this->withToken($this->token)->patchJson("/api/email/campaigns/{$id}", ['subject' => 'Hello', 'html' => '<p>Hi</p>'])->assertOk();
        // The user clears the fields again.
        $this->withToken($this->token)->patchJson("/api/email/campaigns/{$id}", ['subject' => '', 'html' => '', 'preheader' => ''])
            ->assertOk()->assertJsonPath('data.subject', '')->assertJsonPath('data.html', '');
    }

    public function test_a_campaign_can_be_duplicated_as_a_fresh_draft(): void
    {
        $suffix = Str::lower(Str::random(8));
        $contact = $this->contact("c-{$suffix}@example.test");
        $source = EmailCampaign::create($this->campaignPayload([
            'name' => 'Webinar', 'status' => 'sent', 'created_by' => $this->admin->id, 'recipient_count' => 5, 'sent_at' => now(),
            'contact_ids' => [$contact->id], 'tag_ids' => [], 'exclude_tag_ids' => [],
            'variables' => ['name' => ['source' => 'field', 'field' => 'firstname', 'fallback' => '']],
            'from_email' => 'old-sender@medcon-me.com',
        ]));
        EmailCampaignRecipient::create(['email_campaign_id' => $source->id, 'email' => $contact->email, 'status' => 'delivered', 'unsubscribe_token' => Str::random(48)]);

        $response = $this->withToken($this->token)->postJson("/api/email/campaigns/{$source->id}/clone")
            ->assertCreated()
            ->assertJsonPath('data.name', 'Copy of Webinar')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.subject', $source->subject)
            ->assertJsonPath('data.html', $source->html)
            ->assertJsonPath('data.variables.name.field', 'firstname')
            ->assertJsonPath('data.audience.contact_ids', [$contact->id])
            ->assertJsonPath('data.from_email', 'no-reply@medcon-me.com')
            ->assertJsonPath('data.recipient_count', 0)
            ->assertJsonPath('data.stats.sent', 0)
            ->assertJsonPath('data.sent_at', null);

        $this->assertNotSame($source->id, $response->json('data.id'));
        $this->assertSame('sent', $source->fresh()->status);
        $this->assertSame(0, EmailCampaignRecipient::where('email_campaign_id', $response->json('data.id'))->count());
        // The copy is editable.
        $this->withToken($this->token)->patchJson('/api/email/campaigns/'.$response->json('data.id'), ['name' => 'Webinar 2'])->assertOk();
    }

    public function test_a_send_time_can_be_saved_on_a_draft_without_scheduling_it(): void
    {
        $id = $this->withToken($this->token)->postJson('/api/email/campaigns', $this->campaignPayload())->json('data.id');
        $at = now()->addDays(2)->utc()->toIso8601String();

        $this->withToken($this->token)->patchJson("/api/email/campaigns/{$id}", ['scheduled_at' => $at])
            ->assertOk()->assertJsonPath('data.status', 'draft');
        // Stored as Dubai wall-clock time, and the same instant comes back.
        $this->assertEqualsWithDelta(now()->addDays(2)->timestamp, EmailCampaign::find($id)->scheduled_at->timestamp, 5);

        // A saved plan alone never starts a campaign, even when its time has passed.
        EmailCampaign::whereKey($id)->update(['scheduled_at' => now()->subMinute()]);
        $this->assertSame(0, app(\App\Services\Email\EmailCampaignSender::class)->dispatchDue());
        $this->assertSame('draft', EmailCampaign::find($id)->status);

        $this->withToken($this->token)->patchJson("/api/email/campaigns/{$id}", ['scheduled_at' => now()->subHour()->utc()->toIso8601String()])
            ->assertStatus(422)->assertJsonValidationErrors('scheduled_at');
        $this->withToken($this->token)->patchJson("/api/email/campaigns/{$id}", ['scheduled_at' => null])
            ->assertOk()->assertJsonPath('data.scheduled_at', null);
    }

    public function test_users_without_create_permission_cannot_duplicate(): void
    {
        $source = EmailCampaign::create($this->campaignPayload(['created_by' => $this->admin->id]));
        // One request per test: the JWT guard caches the first authenticated user.
        $viewer = User::factory()->create(['access_type' => 'R']);

        $this->withToken(JWTAuth::fromUser($viewer))->postJson("/api/email/campaigns/{$source->id}/clone")->assertForbidden();
    }

    public function test_audience_preview_endpoint(): void
    {
        $suffix = Str::lower(Str::random(8));
        $a = $this->contact("a-{$suffix}@example.test");
        $b = $this->contact("b-{$suffix}@example.test", ['email_marketing_status' => 'unsubscribed']);
        $name = 'Api audience '.$suffix;
        $tag = Tag::create(['name' => $name, 'slug' => Str::slug($name), 'color' => '#1AABE3', 'created_by' => $this->admin->id]);
        $tag->contacts()->attach([$a->id, $b->id]);

        $this->withToken($this->token)->postJson('/api/email/campaigns/audience-preview', ['tag_ids' => [$tag->id]])
            ->assertOk()
            ->assertJsonPath('data.eligible_recipient_count', 1)
            ->assertJsonPath('data.excluded.unsubscribed_count', 1);

        $this->withToken($this->token)->postJson('/api/email/campaigns/audience-preview', [])
            ->assertStatus(422)->assertJsonPath('code', 'EMAIL_AUDIENCE_EMPTY');
    }

    public function test_test_email_prefills_values_from_the_contact_and_accepts_edits(): void
    {
        $suffix = Str::lower(Str::random(8));
        $this->contact("me-{$suffix}@example.test", ['firstname' => 'Majd']);
        $id = $this->withToken($this->token)->postJson('/api/email/campaigns', $this->campaignPayload([
            'variables' => [
                'name' => ['source' => 'field', 'field' => 'firstname', 'fallback' => ''],
                'link' => ['source' => 'text', 'value' => 'https://example.test/live'],
            ],
        ]))->json('data.id');

        $this->withToken($this->token)->postJson("/api/email/campaigns/{$id}/test-values", ['email' => "ME-{$suffix}@example.test"])
            ->assertOk()
            ->assertJsonPath('data.contact_found', true)
            ->assertJsonPath('data.values', ['name' => 'Majd', 'link' => 'https://example.test/live']);

        $this->withToken($this->token)->postJson("/api/email/campaigns/{$id}/test", [
            'emails' => ["me-{$suffix}@example.test", 'other@example.test'],
            'values' => ['name' => 'Edited'],
        ])->assertOk()->assertJsonPath('data.0.sent', true);

        $this->assertCount(2, $this->sent);
        $this->assertSame('[TEST] We are live, Edited', $this->sent[0]->subject);
        $this->assertStringContainsString('href="https://example.test/live"', $this->sent[1]->html);
        $this->assertSame(0, EmailCampaignRecipient::where('email_campaign_id', $id)->count());
    }

    public function test_public_unsubscribe_flow_and_one_click(): void
    {
        $suffix = Str::lower(Str::random(8));
        $contact = $this->contact("dr-{$suffix}@example.test");
        $campaign = EmailCampaign::create($this->campaignPayload(['status' => 'sent', 'created_by' => $this->admin->id]));
        $token = Str::random(48);
        $recipient = EmailCampaignRecipient::create([
            'email_campaign_id' => $campaign->id, 'csv_data_id' => $contact->id, 'email' => $contact->email,
            'status' => 'delivered', 'unsubscribe_token' => $token, 'sent_at' => now(), 'delivered_at' => now(),
        ]);

        $this->getJson("/api/v1/email/unsubscribe/{$token}")
            ->assertOk()->assertJsonPath('data.status', 'subscribed')
            ->assertJsonPath('data.email_masked', 'd******'.substr("dr-{$suffix}", -1).'@e*****e.test');

        // RFC 8058 one-click (form body, no "action").
        $this->post("/api/v1/email/unsubscribe/{$token}", ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertJsonPath('data.status', 'unsubscribed');
        $this->assertSame('unsubscribed', $contact->fresh()->email_marketing_status);
        $this->assertSame('unsubscribed', $recipient->fresh()->status);
        $this->assertTrue(EmailSuppression::where('email', $contact->email)->where('reason', 'unsubscribed')->exists());

        $this->postJson("/api/v1/email/unsubscribe/{$token}", ['action' => 'resubscribe'])->assertOk()->assertJsonPath('data.status', 'subscribed');
        $this->assertSame('subscribed', $contact->fresh()->email_marketing_status);
        // The undone unsubscribe no longer counts in the campaign report.
        $this->assertSame('delivered', $recipient->fresh()->status);
        $this->assertNull($recipient->fresh()->unsubscribed_at);
        $this->withToken($this->token)->getJson("/api/email/campaigns/{$campaign->id}")->assertJsonPath('data.stats.unsubscribed', 0);

        $this->getJson('/api/v1/email/unsubscribe/not-a-real-token-123456')->assertNotFound();
    }

    public function test_suppression_management_rules(): void
    {
        $suffix = Str::lower(Str::random(8));
        $this->withToken($this->token)->postJson('/api/email/suppressions', ['email' => "Manual-{$suffix}@Example.test", 'note' => 'asked by phone'])
            ->assertCreated()->assertJsonPath('data.email', "manual-{$suffix}@example.test")->assertJsonPath('data.reason', 'manual');
        $this->withToken($this->token)->postJson('/api/email/suppressions', ['email' => "manual-{$suffix}@example.test"])->assertStatus(409);

        $bounce = EmailSuppression::create(['email' => "b-{$suffix}@example.test", 'reason' => 'bounce']);
        $this->withToken($this->token)->deleteJson("/api/email/suppressions/{$bounce->id}", [])->assertStatus(409);

        $contact = $this->contact("u-{$suffix}@example.test", ['email_marketing_status' => 'unsubscribed']);
        $unsubscribed = EmailSuppression::create(['email' => $contact->email, 'reason' => 'unsubscribed']);
        $this->withToken($this->token)->deleteJson("/api/email/suppressions/{$unsubscribed->id}", [])->assertOk();
        $this->assertSame('subscribed', $contact->fresh()->email_marketing_status);
    }

    public function test_users_without_email_permissions_are_forbidden(): void
    {
        $viewer = User::factory()->create(['access_type' => 'R']);
        $this->withToken(JWTAuth::fromUser($viewer))->getJson('/api/email/campaigns')->assertForbidden();
        $this->withToken(JWTAuth::fromUser($viewer))->getJson('/api/email/templates')->assertForbidden();
    }

    public function test_template_crud_keeps_only_used_variables(): void
    {
        $id = $this->withToken($this->token)->postJson('/api/email/templates', [
            'name' => 'Live template '.Str::random(5),
            'subject' => 'Live {{name}}',
            'html' => '<p>{{name}}</p>',
            'variables' => ['name' => ['source' => 'field', 'field' => 'firstname'], 'unused' => ['source' => 'text', 'value' => 'x']],
        ])->assertCreated()->assertJsonPath('data.placeholders', ['name'])->assertJsonMissingPath('data.variables.unused')->json('data.id');

        $this->withToken($this->token)->patchJson("/api/email/templates/{$id}", ['html' => '<p>{{name}} {{city}}</p>'])
            ->assertOk()->assertJsonPath('data.placeholders', ['name', 'city']);
        $this->withToken($this->token)->deleteJson("/api/email/templates/{$id}", [])->assertOk();
    }
}
