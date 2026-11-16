<?php

namespace Tests\Feature\Email;

use App\Models\CSVData;
use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailEvent;
use App\Models\EmailSuppression;
use App\Models\User;
use App\Services\Email\SnsMessageVerifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** SNS signature checking is covered by SnsMessageVerifierTest; here it is bypassed. */
class SesWebhookTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private EmailCampaign $campaign;

    private EmailCampaignRecipient $recipient;

    private CSVData $contact;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(SnsMessageVerifier::class, new class extends SnsMessageVerifier
        {
            public function verify(string $rawBody): array
            {
                return json_decode($rawBody, true);
            }
        });
        $this->admin = User::factory()->create(['access_type' => 'FULL']);
        $email = 'dr-'.Str::lower(Str::random(8)).'@example.test';
        $this->contact = CSVData::withoutSyncingToSearch(fn () => CSVData::create([
            'firstname' => 'Ali', 'lastname' => 'X', 'email' => $email, 'country' => 'UAE',
            'speciality' => 'Cardiology', 'user_id' => $this->admin->id,
        ]));
        $this->campaign = EmailCampaign::create([
            'name' => 'Live', 'subject' => 'Live', 'from_name' => 'Medcon', 'from_email' => 'no-reply@medcon-me.com',
            'html' => '<p>Hi</p>', 'status' => 'sent', 'created_by' => $this->admin->id,
        ]);
        $this->recipient = EmailCampaignRecipient::create([
            'email_campaign_id' => $this->campaign->id, 'csv_data_id' => $this->contact->id, 'email' => $email,
            'status' => 'sent', 'ses_message_id' => 'ses-'.Str::random(10), 'unsubscribe_token' => Str::random(48), 'sent_at' => now(),
        ]);
    }

    private function event(string $type, array $detail = [], ?string $snsId = null): \Illuminate\Testing\TestResponse
    {
        $key = match ($type) { 'Rendering Failure' => 'failure', default => lcfirst($type) };
        $event = array_merge([
            'eventType' => $type,
            'mail' => [
                'timestamp' => '2026-11-16T10:00:00.000Z',
                'messageId' => $this->recipient->ses_message_id,
                'destination' => [$this->recipient->email],
                'tags' => ['campaign_id' => [(string) $this->campaign->id], 'recipient_id' => [(string) $this->recipient->id]],
            ],
        ], $detail === [] ? [] : [$key => $detail]);

        return $this->call('POST', '/api/webhooks/ses', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode([
            'Type' => 'Notification',
            'MessageId' => $snsId ?? (string) Str::uuid(),
            'TopicArn' => 'arn:aws:sns:eu-north-1:123456789012:ses-events',
            'Message' => json_encode($event),
        ]));
    }

    public function test_delivery_open_click_update_stats_and_never_go_backwards(): void
    {
        $this->event('Delivery', ['timestamp' => '2026-11-16T10:00:05.000Z'])->assertOk();
        $this->event('Click', ['timestamp' => '2026-11-16T10:02:00.000Z', 'link' => 'https://example.test/live'])->assertOk();
        $this->event('Click', ['timestamp' => '2026-11-16T10:03:00.000Z', 'link' => 'https://example.test/live'])->assertOk();
        $this->event('Open', ['timestamp' => '2026-11-16T10:04:00.000Z'])->assertOk();

        $recipient = $this->recipient->fresh();
        $this->assertSame('clicked', $recipient->status); // a later open does not downgrade
        $this->assertSame(2, $recipient->click_count);
        $this->assertSame(1, $recipient->open_count);
        // Amazon UTC timestamps are stored in Dubai time (+4h).
        $this->assertSame('2026-11-16 14:00:05', $recipient->delivered_at->format('Y-m-d H:i:s'));

        $token = JWTAuth::fromUser($this->admin);
        $this->withToken($token)->getJson("/api/email/campaigns/{$this->campaign->id}/links")
            ->assertOk()->assertJsonPath('data.0', ['url' => 'https://example.test/live', 'clicks' => 2, 'unique_clicks' => 1]);
        $this->withToken($token)->getJson("/api/email/campaigns/{$this->campaign->id}")
            ->assertJsonPath('data.stats.delivered', 1)->assertJsonPath('data.stats.unique_clicked', 1)->assertJsonPath('data.stats.clicked', 2);
    }

    public function test_a_redelivered_sns_message_is_processed_once(): void
    {
        $this->event('Open', ['timestamp' => '2026-11-16T10:04:00.000Z'], 'same-sns-id')->assertOk();
        $this->event('Open', ['timestamp' => '2026-11-16T10:04:00.000Z'], 'same-sns-id')->assertOk();

        $this->assertSame(1, $this->recipient->fresh()->open_count);
        $this->assertSame(1, EmailEvent::where('sns_message_id', 'same-sns-id')->count());
    }

    public function test_permanent_bounce_suppresses_and_transient_does_not(): void
    {
        $this->event('Bounce', ['bounceType' => 'Transient', 'bounceSubType' => 'MailboxFull', 'bouncedRecipients' => [['emailAddress' => $this->recipient->email]]])->assertOk();
        $this->assertFalse(EmailSuppression::where('email', $this->recipient->email)->exists());
        $this->assertSame('sent', $this->recipient->fresh()->status);

        $this->event('Bounce', ['bounceType' => 'Permanent', 'bounceSubType' => 'General', 'bouncedRecipients' => [['emailAddress' => strtoupper($this->recipient->email), 'diagnosticCode' => 'smtp; 550 user unknown']]])->assertOk();
        $recipient = $this->recipient->fresh();
        $this->assertSame('bounced', $recipient->status);
        $this->assertSame('Permanent/General', $recipient->bounce_type);
        $this->assertSame('smtp; 550 user unknown', $recipient->error_message);
        $this->assertSame('bounce', EmailSuppression::where('email', $this->recipient->email)->value('reason'));
        $this->assertSame('bounced', $this->contact->fresh()->email_marketing_status);
    }

    public function test_complaint_suppresses_and_wins_over_previous_reason(): void
    {
        EmailSuppression::create(['email' => $this->recipient->email, 'reason' => 'unsubscribed']);
        $this->event('Complaint', ['complainedRecipients' => [['emailAddress' => $this->recipient->email]], 'complaintFeedbackType' => 'abuse'])->assertOk();

        $this->assertSame('complained', $this->recipient->fresh()->status);
        $this->assertSame('complaint', EmailSuppression::where('email', $this->recipient->email)->value('reason'));
        $this->assertSame('complained', $this->contact->fresh()->email_marketing_status);

        // Engagement after a complaint does not change the final state.
        $this->event('Open', ['timestamp' => '2026-11-16T11:00:00.000Z'])->assertOk();
        $this->assertSame('complained', $this->recipient->fresh()->status);
    }

    public function test_events_for_unknown_messages_are_stored_without_errors(): void
    {
        $this->recipient->update(['ses_message_id' => 'other']);
        $this->recipient->delete();

        $this->event('Delivery', ['timestamp' => '2026-11-16T10:00:05.000Z'], 'orphan-1')->assertOk();
        $this->assertNull(EmailEvent::where('sns_message_id', 'orphan-1')->value('email_campaign_recipient_id'));
    }

    public function test_subscription_confirmation_calls_amazon_and_rejects_foreign_urls(): void
    {
        Http::fake(['sns.eu-north-1.amazonaws.com/*' => Http::response('<ConfirmSubscriptionResponse/>', 200)]);
        $post = fn (string $url) => $this->call('POST', '/api/webhooks/ses', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode([
            'Type' => 'SubscriptionConfirmation', 'MessageId' => 'c-1', 'TopicArn' => 'arn:aws:sns:eu-north-1:123456789012:ses-events',
            'SubscribeURL' => $url,
        ]));

        $post('https://sns.eu-north-1.amazonaws.com/?Action=ConfirmSubscription&Token=abc')->assertOk();
        Http::assertSentCount(1);
        $post('https://attacker.example.com/confirm')->assertStatus(400);
        Http::assertSentCount(1);
    }

    public function test_unsigned_requests_are_rejected_with_the_real_verifier(): void
    {
        // The real verifier with its Http certificate client (faked: nothing leaves the machine).
        Http::fake(['*' => Http::response('', 404)]);
        $this->app->instance(SnsMessageVerifier::class, new SnsMessageVerifier());

        $this->call('POST', '/api/webhooks/ses', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode([
            'Type' => 'Notification', 'MessageId' => 'forged', 'TopicArn' => 'arn:aws:sns:eu-north-1:1:x',
            'Message' => json_encode(['eventType' => 'Bounce']), 'Timestamp' => '2026-11-16T10:00:00.000Z',
            'SignatureVersion' => '1', 'Signature' => base64_encode('nope'),
            'SigningCertURL' => 'https://sns.eu-north-1.amazonaws.com/cert.pem',
        ]))->assertStatus(403);
        $this->assertFalse(EmailEvent::where('sns_message_id', 'forged')->exists());

        $this->call('POST', '/api/webhooks/ses', [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'not json')->assertStatus(400);
    }
}
