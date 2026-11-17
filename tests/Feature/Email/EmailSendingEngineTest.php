<?php

namespace Tests\Feature\Email;

use App\Jobs\SendEmailCampaignBatch;
use App\Jobs\StartEmailCampaign;
use App\Models\CSVData;
use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailSuppression;
use App\Models\Tag;
use App\Models\User;
use App\Services\Email\EmailCampaignSender;
use App\Services\Email\EmailMessage;
use App\Services\Email\EmailSendPacer;
use App\Services\Email\EmailTransport;
use App\Services\Email\EmailTransportException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Sending engine on the local database (rolled back); SES and sleeping are faked. */
class EmailSendingEngineTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private string $token;

    /** Programmable fake: address => list of outcomes ('ok' | exception kind), consumed in order. */
    private FakeEngineTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'email_marketing.allowed_from_domains' => ['medcon-me.com'],
            'email_marketing.bulk_sending_enabled' => true,
            'email_marketing.require_async_queue' => false,
            'email_marketing.recipient_allowlist' => [],
            'email_marketing.daily_cap' => 0,
            'email_marketing.batch_size' => 200,
        ]);
        $this->transport = new FakeEngineTransport();
        $this->app->instance(EmailTransport::class, $this->transport);
        $this->app->instance(EmailSendPacer::class, new class extends EmailSendPacer
        {
            public function waveSize(): int
            {
                return 2;
            }

            public function finishWave(float $startedAt): void {}
        });
        $this->admin = User::factory()->create(['access_type' => 'FULL']);
        $this->token = JWTAuth::fromUser($this->admin);
    }

    private function contact(string $email, array $attributes = []): CSVData
    {
        return CSVData::withoutSyncingToSearch(fn () => CSVData::create(array_merge([
            'firstname' => 'Doc', 'lastname' => 'Tor', 'email' => $email,
            'country' => 'UAE', 'speciality' => 'Cardiology', 'user_id' => $this->admin->id,
        ], $attributes)));
    }

    /** @return array{0: EmailCampaign, 1: array<string, CSVData>} */
    private function campaignFor(array $emails, array $overrides = []): array
    {
        $suffix = Str::lower(Str::random(8));
        $contacts = [];
        foreach ($emails as $key => $attributes) {
            $contacts[$key] = $this->contact("{$key}-{$suffix}@example.test", $attributes);
        }
        $name = 'Engine '.$suffix;
        $tag = Tag::create(['name' => $name, 'slug' => Str::slug($name), 'color' => '#1AABE3', 'created_by' => $this->admin->id]);
        $tag->contacts()->attach(collect($contacts)->pluck('id')->all());

        $campaign = EmailCampaign::create(array_merge([
            'name' => 'Live now', 'subject' => 'Live now, {{name}}', 'from_name' => 'Medcon',
            'from_email' => 'no-reply@medcon-me.com', 'html' => '<body><p>Dear Doctor. {{name}}</p></body>',
            'variables' => ['name' => ['source' => 'field', 'field' => 'firstname', 'fallback' => '']],
            'tag_ids' => [$tag->id], 'contact_ids' => [], 'exclude_tag_ids' => [],
            'status' => 'draft', 'created_by' => $this->admin->id,
        ], $overrides));

        return [$campaign, $contacts];
    }

    private function runEngine(EmailCampaign $campaign): void
    {
        Queue::fake();
        $sender = app(EmailCampaignSender::class);
        $sender->start($campaign->id);
        Queue::assertPushed(SendEmailCampaignBatch::class, function (SendEmailCampaignBatch $job) use ($sender) {
            $sender->processBatch($job->campaignId, $job->recipientIds);

            return true;
        });
    }

    public function test_send_endpoint_guards(): void
    {
        [$campaign] = $this->campaignFor(['a' => []]);

        config(['email_marketing.bulk_sending_enabled' => false]);
        $this->withToken($this->token)->postJson("/api/email/campaigns/{$campaign->id}/send", [])->assertStatus(423);

        config(['email_marketing.bulk_sending_enabled' => true, 'email_marketing.require_async_queue' => true, 'queue.default' => 'sync']);
        $this->withToken($this->token)->postJson("/api/email/campaigns/{$campaign->id}/send", [])->assertStatus(409)->assertJsonPath('code', 'EMAIL_QUEUE_REQUIRED');

        config(['email_marketing.require_async_queue' => false]);
        $campaign->update(['html' => '<p>{{name}} {{link}}</p>']);
        $this->withToken($this->token)->postJson("/api/email/campaigns/{$campaign->id}/send", [])->assertStatus(422)->assertJsonPath('code', 'EMAIL_VARIABLES_INCOMPLETE');
    }

    public function test_an_incomplete_draft_cannot_be_sent_and_the_sender_is_forced_to_the_setup(): void
    {
        config(['email_marketing.from_email' => 'no-reply@medcon-me.com', 'email_marketing.reply_to' => 'info@medcon-me.com']);
        Queue::fake();
        [$campaign] = $this->campaignFor(['a' => []], ['subject' => '', 'html' => '', 'variables' => []]);

        $this->withToken($this->token)->postJson("/api/email/campaigns/{$campaign->id}/send", [])
            ->assertStatus(422)->assertJsonPath('code', 'EMAIL_CONTENT_INCOMPLETE');

        $campaign->update(['subject' => 'Live', 'html' => '<p>Hi</p>', 'from_email' => 'old@medcon-me.com', 'reply_to' => null]);
        $this->withToken($this->token)->postJson("/api/email/campaigns/{$campaign->id}/send", [])->assertStatus(202);
        $this->assertSame('no-reply@medcon-me.com', $campaign->fresh()->from_email);
        $this->assertSame('info@medcon-me.com', $campaign->fresh()->reply_to);
    }

    public function test_send_now_and_schedule(): void
    {
        Queue::fake();
        [$campaign] = $this->campaignFor(['a' => []]);
        [$scheduled] = $this->campaignFor(['b' => []]);

        $this->withToken($this->token)->postJson("/api/email/campaigns/{$campaign->id}/send", [])
            ->assertStatus(202)->assertJsonPath('data.status', 'sending');
        Queue::assertPushedOn('email', StartEmailCampaign::class);

        $at = now()->addHour()->utc()->toIso8601String();
        $this->withToken($this->token)->postJson("/api/email/campaigns/{$scheduled->id}/send", ['scheduled_at' => $at])
            ->assertStatus(202)->assertJsonPath('data.status', 'scheduled');

        // Stored in Dubai time: a UTC instant one hour ahead must still be one hour ahead.
        $this->assertEqualsWithDelta(3600, now()->diffInSeconds($scheduled->fresh()->scheduled_at, false), 5);
        // Not due yet, then due.
        $this->assertSame(0, app(EmailCampaignSender::class)->dispatchDue());
        $scheduled->update(['scheduled_at' => now()->subMinute()]);
        $this->assertGreaterThanOrEqual(1, app(EmailCampaignSender::class)->dispatchDue());
        $this->assertSame('sending', $scheduled->fresh()->status);

        $this->withToken($this->token)->postJson("/api/email/campaigns/{$campaign->id}/send", [])->assertStatus(409);
    }

    public function test_full_send_with_exclusions_late_unsubscribe_retries_and_rejections(): void
    {
        [$campaign, $contacts] = $this->campaignFor([
            'ok' => ['firstname' => 'Ahmad'],
            'noname' => ['firstname' => ''],
            'gone' => ['email_marketing_status' => 'unsubscribed'],
            'late' => [],
            'throttled' => [],
            'rejected' => [],
        ]);
        $campaign->update(['status' => 'sending', 'started_at' => now()]);
        $this->transport->plan($contacts['throttled']->email, ['retryable', 'ok']);
        $this->transport->plan($contacts['rejected']->email, ['recipient']);

        Queue::fake();
        $sender = app(EmailCampaignSender::class);
        $sender->start($campaign->id);
        $this->assertSame(5, $campaign->fresh()->recipient_count); // "gone" excluded at snapshot
        $this->assertSame(1, $campaign->fresh()->excluded_unsubscribed_count);

        // Unsubscribes after the snapshot but before sending.
        EmailSuppression::create(['email' => $contacts['late']->email, 'reason' => 'unsubscribed']);

        Queue::assertPushed(SendEmailCampaignBatch::class, function (SendEmailCampaignBatch $job) use ($sender) {
            $this->assertNull($sender->processBatch($job->campaignId, $job->recipientIds));

            return true;
        });

        $status = EmailCampaignRecipient::where('email_campaign_id', $campaign->id)->pluck('status', 'email');
        $this->assertSame('sent', $status[$contacts['ok']->email]);
        $this->assertSame('sent', $status[$contacts['noname']->email]);
        $this->assertSame('suppressed', $status[$contacts['late']->email]);
        $this->assertSame('sent', $status[$contacts['throttled']->email]);
        $this->assertSame('failed', $status[$contacts['rejected']->email]);
        $this->assertSame('sent', $campaign->fresh()->status);

        $ok = $this->transport->messageTo($contacts['ok']->email);
        $this->assertSame('Live now, Ahmad', $ok->subject);
        $this->assertStringContainsString('Dear Doctor. Ahmad', $ok->html);
        $this->assertStringContainsString('Dear Doctor. </p>', $this->transport->messageTo($contacts['noname']->email)->html);
        $recipient = EmailCampaignRecipient::where('email', $contacts['ok']->email)->first();
        $this->assertSame((string) $recipient->id, $ok->tags['recipient_id']);
        $this->assertStringEndsWith('/'.$recipient->unsubscribe_token.'>', $ok->headers['List-Unsubscribe']);
        $this->assertNotNull($recipient->ses_message_id);
    }

    public function test_fatal_error_stops_the_campaign_and_keeps_recipients_pending(): void
    {
        [$campaign, $contacts] = $this->campaignFor(['a' => [], 'b' => [], 'c' => []]);
        $campaign->update(['status' => 'sending']);
        foreach ($contacts as $contact) {
            $this->transport->plan($contact->email, ['fatal']);
        }

        $this->runEngine($campaign);

        $this->assertSame('failed', $campaign->fresh()->status);
        $this->assertStringContainsString('SendingPausedException', $campaign->fresh()->last_error);
        $this->assertSame(0, EmailCampaignRecipient::where('email_campaign_id', $campaign->id)->where('status', '!=', 'pending')->count());
    }

    public function test_quota_and_daily_cap_pause_the_batch(): void
    {
        [$campaign, $contacts] = $this->campaignFor(['a' => [], 'b' => []]);
        $campaign->update(['status' => 'sending']);
        $this->transport->plan($contacts['a']->email, ['quota']);
        Queue::fake();
        $sender = app(EmailCampaignSender::class);
        $sender->start($campaign->id);
        $ids = $campaign->recipients()->pluck('id')->all();

        $this->assertSame(900, $sender->processBatch($campaign->id, $ids));
        $this->assertSame('pending', EmailCampaignRecipient::where('email', $contacts['a']->email)->value('status'));

        config(['email_marketing.daily_cap' => 1]);
        EmailCampaignRecipient::whereKey($ids[1])->update(['sent_at' => now(), 'status' => 'sent']);
        $wait = $sender->processBatch($campaign->id, $ids);
        $this->assertGreaterThanOrEqual(60, $wait);
    }

    public function test_cancel_and_allowlist(): void
    {
        [$campaign, $contacts] = $this->campaignFor(['me' => [], 'other' => []]);
        $campaign->update(['status' => 'sending']);
        config(['email_marketing.recipient_allowlist' => [mb_strtolower($contacts['me']->email)]]);

        $this->runEngine($campaign);
        $status = EmailCampaignRecipient::where('email_campaign_id', $campaign->id)->pluck('status', 'email');
        $this->assertSame('sent', $status[$contacts['me']->email]);
        $this->assertSame('suppressed', $status[$contacts['other']->email]);

        [$second] = $this->campaignFor(['x' => []]);
        $second->update(['status' => 'scheduled', 'scheduled_at' => now()->addDay()]);
        $this->withToken($this->token)->postJson("/api/email/campaigns/{$second->id}/cancel", [])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->withToken($this->token)->postJson("/api/email/campaigns/{$second->id}/cancel", [])->assertStatus(409);
        $this->assertNull(app(EmailCampaignSender::class)->processBatch($second->id, [1]));
    }

    public function test_stuck_queued_recipients_are_failed_not_resent(): void
    {
        [$campaign] = $this->campaignFor(['a' => []]);
        $campaign->update(['status' => 'sending']);
        Queue::fake();
        app(EmailCampaignSender::class)->start($campaign->id);
        $recipient = $campaign->recipients()->first();
        EmailCampaignRecipient::whereKey($recipient->id)->update(['status' => 'queued']);
        EmailCampaignRecipient::whereKey($recipient->id)->toBase()->update(['updated_at' => now()->subMinutes(20)]);

        $this->assertGreaterThanOrEqual(1, app(EmailCampaignSender::class)->recoverStuck());
        $this->assertSame('failed', $recipient->fresh()->status);
        $this->assertSame('sent', $campaign->fresh()->status);
        $this->assertSame([], $this->transport->sent);
    }
}

class FakeEngineTransport implements EmailTransport
{
    /** @var list<EmailMessage> */
    public array $sent = [];

    private array $plans = [];

    public function plan(string $email, array $outcomes): void
    {
        $this->plans[mb_strtolower($email)] = $outcomes;
    }

    public function messageTo(string $email): EmailMessage
    {
        return collect($this->sent)->first(fn (EmailMessage $message) => $message->to === mb_strtolower($email));
    }

    public function send(EmailMessage $message): string
    {
        $key = mb_strtolower($message->to);
        $queue = $this->plans[$key] ?? [];
        $outcome = array_shift($queue) ?? 'ok';
        $this->plans[$key] = $queue;
        if ($outcome !== 'ok') {
            throw new EmailTransportException($outcome.' failure', $outcome, $outcome === 'fatal' ? 'SendingPausedException' : null);
        }
        $this->sent[] = $message;

        return 'msg-'.Str::random(12);
    }

    public function sendBatch(array $messages): array
    {
        $results = [];
        foreach ($messages as $key => $message) {
            try {
                $results[$key] = $this->send($message);
            } catch (EmailTransportException $exception) {
                $results[$key] = $exception;
            }
        }

        return $results;
    }
}
