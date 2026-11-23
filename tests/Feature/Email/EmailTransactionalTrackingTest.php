<?php

namespace Tests\Feature\Email;

use App\Models\EmailApiKey;
use App\Models\EmailDomain;
use App\Models\EmailSuppression;
use App\Models\EmailTransactionalMessage;
use App\Models\User;
use App\Services\Email\EmailApiKeyService;
use App\Services\Email\EmailEventProcessor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** SES events update transactional messages; the status endpoint and the admin log read them. */
class EmailTransactionalTrackingTest extends TestCase
{
    use DatabaseTransactions;

    private EmailDomain $domain;

    private EmailApiKey $apiKey;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('email-api-key-failures:127.0.0.1');
        $user = User::factory()->create(['access_type' => 'FULL']);
        $this->domain = EmailDomain::create(['domain' => 'track-test.com', 'status' => 'verified', 'verified_at' => now()]);
        [$this->apiKey, $this->key] = app(EmailApiKeyService::class)->create(['name' => 'Tracker', 'domain_ids' => [$this->domain->id]], $user->id);
    }

    private function message(array $attributes = []): EmailTransactionalMessage
    {
        return EmailTransactionalMessage::create($attributes + [
            'api_key_id' => $this->apiKey->id, 'domain_id' => $this->domain->id,
            'from_email' => 'a@track-test.com', 'to_email' => 'doctor@example.com', 'subject' => 'Hi',
            'status' => 'sent', 'provider_message_id' => 'ses-'.uniqid(),
        ]);
    }

    private function event(EmailTransactionalMessage $message, string $type, array $extra = []): array
    {
        return [
            'eventType' => $type,
            'mail' => ['messageId' => $message->provider_message_id, 'tags' => ['transactional_id' => [$message->public_id]], 'timestamp' => now()->toIso8601String()],
        ] + $extra;
    }

    private function process(array $event): bool
    {
        return app(EmailEventProcessor::class)->process('sns-'.uniqid(), $event);
    }

    public function test_delivery_marks_the_message_delivered(): void
    {
        $message = $this->message();
        $this->assertTrue($this->process($this->event($message, 'Delivery')));

        $message->refresh();
        $this->assertSame('delivered', $message->status);
        $this->assertNotNull($message->delivered_at);
        $this->assertSame($message->id, (int) DB::table('email_events')->latest('id')->value('transactional_message_id'));
    }

    public function test_message_is_found_by_ses_id_when_the_tag_is_missing(): void
    {
        $message = $this->message();
        $event = $this->event($message, 'Delivery');
        unset($event['mail']['tags']);
        $this->process($event);

        $this->assertSame('delivered', $message->fresh()->status);
    }

    public function test_permanent_bounce_marks_bounced_and_suppresses_the_address(): void
    {
        $message = $this->message(['to_email' => 'gone@example.com']);
        $this->process($this->event($message, 'Bounce', ['bounce' => [
            'bounceType' => 'Permanent', 'bounceSubType' => 'General',
            'bouncedRecipients' => [['emailAddress' => 'gone@example.com', 'diagnosticCode' => 'smtp; 550 no such user']],
        ]]));

        $message->refresh();
        $this->assertSame('bounced', $message->status);
        $this->assertSame('Permanent/General', $message->bounce_type);
        $this->assertTrue(EmailSuppression::where('email', 'gone@example.com')->exists());
    }

    public function test_transient_bounce_does_not_change_the_status(): void
    {
        $message = $this->message();
        $this->process($this->event($message, 'Bounce', ['bounce' => ['bounceType' => 'Transient', 'bouncedRecipients' => [['emailAddress' => 'doctor@example.com']]]]));

        $this->assertSame('sent', $message->fresh()->status);
    }

    public function test_complaint_wins_and_a_late_delivery_does_not_undo_it(): void
    {
        $message = $this->message();
        $this->process($this->event($message, 'Complaint', ['complaint' => ['complainedRecipients' => [['emailAddress' => 'doctor@example.com']]]]));
        $this->process($this->event($message, 'Delivery'));

        $message->refresh();
        $this->assertSame('complained', $message->status);
        $this->assertNotNull($message->delivered_at);
    }

    public function test_a_redelivered_sns_message_is_ignored(): void
    {
        $message = $this->message();
        $event = $this->event($message, 'Delivery');
        $this->assertTrue(app(EmailEventProcessor::class)->process('same-sns-id', $event));
        $this->assertFalse(app(EmailEventProcessor::class)->process('same-sns-id', $event));
    }

    public function test_the_status_endpoint_only_shows_messages_of_the_calling_key(): void
    {
        $message = $this->message(['status' => 'delivered', 'delivered_at' => now()]);
        $other = User::factory()->create(['access_type' => 'FULL']);
        [, $otherKey] = app(EmailApiKeyService::class)->create(['name' => 'Other', 'domain_ids' => [$this->domain->id]], $other->id);

        $this->getJson("/api/v1/transactional/messages/{$message->public_id}", ['Authorization' => "Bearer {$this->key}"])
            ->assertOk()->assertJsonPath('data.status', 'delivered')->assertJsonPath('data.id', $message->public_id);
        $this->getJson("/api/v1/transactional/messages/{$message->public_id}", ['Authorization' => "Bearer {$otherKey}"])
            ->assertStatus(404)->assertJsonPath('code', 'MESSAGE_NOT_FOUND');
        $this->getJson("/api/v1/transactional/messages/{$message->public_id}")->assertStatus(401);
    }

    public function test_the_admin_log_requires_the_permission(): void
    {
        $this->message();
        $user = User::factory()->create(['access_type' => 'R']);
        $this->actingAs($user, 'api')->getJson('/api/email/messages')->assertForbidden();
    }

    public function test_a_bounce_of_a_cc_address_does_not_mark_the_main_message_bounced(): void
    {
        $message = $this->message(['cc' => ['boss@example.com']]);
        $this->process($this->event($message, 'Bounce', ['bounce' => ['bounceType' => 'Permanent', 'bouncedRecipients' => [['emailAddress' => 'boss@example.com']]]]));

        $this->assertSame('sent', $message->fresh()->status);
        $this->assertTrue(EmailSuppression::where('email', 'boss@example.com')->exists()); // still protected from now on
    }
}
