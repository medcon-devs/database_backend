<?php

namespace Tests\Feature\Email;

use App\Jobs\SendTransactionalEmail;
use App\Models\EmailApiKey;
use App\Models\EmailDomain;
use App\Models\EmailSenderProfile;
use App\Models\EmailSuppression;
use App\Models\EmailTemplate;
use App\Models\EmailTransactionalMessage;
use App\Models\User;
use App\Services\Email\EmailMessage;
use App\Services\Email\EmailTransport;
use App\Services\Email\EmailTransportException;
use App\Services\Email\EmailApiKeyService;
use App\Services\Email\TransactionalEmailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** POST /api/v1/transactional/send: validation, limits, idempotency and delivery. No email leaves the machine. */
class EmailTransactionalApiTest extends TestCase
{
    use DatabaseTransactions;

    private string $key;

    private EmailApiKey $apiKey;

    private EmailDomain $domain;

    /** @var list<EmailMessage> */
    private array $sent = [];

    private ?EmailTransportException $failWith = null;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('email-api-key-failures:127.0.0.1');
        config([
            'email_marketing.transactional.enabled' => true,
            'email_marketing.recipient_allowlist' => [],
            'email_marketing.from_name' => 'Medcon',
        ]);

        $sent = &$this->sent;
        $fail = &$this->failWith;
        $this->app->instance(EmailTransport::class, new class($sent, $fail) implements EmailTransport
        {
            public function __construct(private array &$sent, private ?EmailTransportException &$fail) {}

            public function send(EmailMessage $message): string
            {
                if ($this->fail) {
                    throw $this->fail;
                }
                $this->sent[] = $message;

                return 'ses-'.count($this->sent);
            }

            public function sendBatch(array $messages): array
            {
                return array_map(fn (EmailMessage $m) => $this->send($m), $messages);
            }
        });

        $user = User::factory()->create(['access_type' => 'FULL']);
        $this->domain = EmailDomain::create(['domain' => 'gea-cme.com', 'status' => 'verified', 'verified_at' => now()]);
        EmailSenderProfile::create(['domain_id' => $this->domain->id, 'name' => 'GEA', 'from_name' => 'GEA CME', 'from_email' => 'cme@gea-cme.com']);
        [$this->apiKey, $this->key] = app(EmailApiKeyService::class)->create(['name' => 'Website', 'domain_ids' => [$this->domain->id]], $user->id);
    }

    private function send(array $body = [], array $headers = [], ?string $key = null)
    {
        $payload = array_merge(['from' => 'cme@gea-cme.com', 'to' => 'doctor@example.com', 'subject' => 'Hello {{name}}', 'html' => '<p>Hi {{name}}, code {{code}}</p>', 'variables' => ['name' => 'Ahmad', 'code' => '4821']], $body);

        return $this->withHeaders(array_merge(['Authorization' => 'Bearer '.($key ?? $this->key)], $headers))->postJson('/api/v1/transactional/send', $payload);
    }

    public function test_an_accepted_email_is_queued_on_the_priority_queue_and_has_no_unsubscribe_footer(): void
    {
        Queue::fake();
        $response = $this->send()->assertStatus(202)->assertJsonPath('data.status', 'queued')->assertJsonPath('data.duplicate', false);

        Queue::assertPushedOn('email-priority', SendTransactionalEmail::class);
        $message = EmailTransactionalMessage::where('public_id', $response->json('data.id'))->firstOrFail();
        $this->assertSame('Hello Ahmad', $message->subject);
        $this->assertStringContainsString('code 4821', $message->html);
        $this->assertStringNotContainsStringIgnoringCase('unsubscribe', $message->html);
        $this->assertSame('GEA CME', $message->from_name); // taken from the sender profile
    }

    public function test_the_queued_job_sends_the_message_and_erases_the_body(): void
    {
        config(['queue.default' => 'sync']);
        $id = $this->send(['to' => 'Doctor@Example.com', 'reference' => 'order-77'])->assertStatus(202)->json('data.id');

        $this->assertCount(1, $this->sent);
        $mail = $this->sent[0];
        $this->assertSame('doctor@example.com', $mail->to);
        $this->assertSame('cme@gea-cme.com', $mail->fromEmail);
        $this->assertSame([], $mail->headers); // no List-Unsubscribe
        $this->assertSame($id, $mail->tags['transactional_id']);

        $message = EmailTransactionalMessage::where('public_id', $id)->firstOrFail();
        $this->assertSame('sent', $message->status);
        $this->assertSame('ses-1', $message->provider_message_id);
        $this->assertNull($message->html);
        $this->assertNull($message->text);
    }

    public function test_html_in_variables_is_escaped_and_scripts_are_removed(): void
    {
        Queue::fake();
        $id = $this->send(['html' => '<p>{{name}}</p><script>alert(1)</script>', 'subject' => 'Hi', 'variables' => ['name' => '<b>x</b>']])->assertStatus(202)->json('data.id');
        $html = EmailTransactionalMessage::where('public_id', $id)->value('html');
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<script', $html);
    }

    public function test_it_uses_a_template_and_demands_every_variable(): void
    {
        Queue::fake();
        $template = EmailTemplate::create(['name' => 'T', 'subject' => 'Welcome {{name}}', 'html' => '<p>Dear {{name}}</p>', 'variables' => [], 'created_by' => User::factory()->create()->id]);

        $this->send(['template_id' => $template->id, 'subject' => null, 'html' => null, 'variables' => ['name' => 'Sara']])->assertStatus(202);
        $this->assertSame('Welcome Sara', EmailTransactionalMessage::latest('id')->value('subject'));

        $this->send(['template_id' => $template->id, 'subject' => null, 'html' => null, 'variables' => []])
            ->assertStatus(422)->assertJsonPath('code', 'MISSING_VARIABLES')->assertJsonPath('missing', ['name']);
    }

    public function test_a_key_cannot_send_from_another_domain_or_an_unverified_one(): void
    {
        Queue::fake();
        $this->send(['from' => 'x@medcon-me.com'])->assertStatus(403)->assertJsonPath('code', 'SENDER_DOMAIN_NOT_ALLOWED');

        $this->domain->update(['status' => 'pending']);
        $this->send()->assertStatus(403);
        Queue::assertNothingPushed();
    }

    public function test_any_address_on_an_allowed_domain_may_be_used(): void
    {
        Queue::fake();
        $this->send(['from' => 'webinars@gea-cme.com', 'from_name' => "Line1\nLine2"])->assertStatus(202);
        $message = EmailTransactionalMessage::latest('id')->firstOrFail();
        $this->assertSame('webinars@gea-cme.com', $message->from_email);
        $this->assertSame('Line1 Line2', $message->from_name);
    }

    public function test_the_same_idempotency_key_returns_the_first_message_without_sending_twice(): void
    {
        Queue::fake();
        $first = $this->send([], ['Idempotency-Key' => 'order-1'])->assertStatus(202)->json('data.id');
        $second = $this->send([], ['Idempotency-Key' => 'order-1'])->assertStatus(200)->assertJsonPath('data.duplicate', true);

        $this->assertSame($first, $second->json('data.id'));
        $this->assertSame(1, EmailTransactionalMessage::where('api_key_id', $this->apiKey->id)->count());
        Queue::assertPushed(SendTransactionalEmail::class, 1);
    }

    public function test_the_daily_limit_is_enforced_per_key(): void
    {
        Queue::fake();
        $this->apiKey->update(['daily_limit' => 2]);
        $this->send()->assertStatus(202);
        $this->send()->assertStatus(202);
        $this->send()->assertStatus(429)->assertJsonPath('code', 'DAILY_LIMIT_REACHED');
    }

    public function test_bounced_and_complained_addresses_are_blocked_but_unsubscribed_ones_are_not(): void
    {
        Queue::fake();
        EmailSuppression::create(['email' => 'bounced@example.com', 'reason' => 'bounce']);
        EmailSuppression::create(['email' => 'optout@example.com', 'reason' => 'unsubscribed']);

        $this->send(['to' => 'bounced@example.com'])->assertStatus(422)->assertJsonPath('code', 'RECIPIENT_SUPPRESSED');
        $this->send(['to' => 'optout@example.com'])->assertStatus(202); // a login code still has to arrive
    }

    public function test_it_is_off_unless_enabled_and_respects_the_test_allowlist(): void
    {
        Queue::fake();
        config(['email_marketing.transactional.enabled' => false]);
        $this->send()->assertStatus(503)->assertJsonPath('code', 'TRANSACTIONAL_DISABLED');

        config(['email_marketing.transactional.enabled' => true, 'email_marketing.recipient_allowlist' => ['@medcon.ae']]);
        $this->send(['to' => 'doctor@example.com'])->assertStatus(422)->assertJsonPath('code', 'RECIPIENT_NOT_ALLOWED');
        $this->send(['to' => 'me@medcon.ae'])->assertStatus(202);
    }

    public function test_validation_and_authentication_errors(): void
    {
        Queue::fake();
        $this->send(['to' => 'not-an-email'])->assertStatus(422);
        $this->send(['subject' => null, 'html' => null])->assertStatus(422);
        $this->send(['variables' => ['bad key!' => 'x']])->assertStatus(422)->assertJsonPath('code', 'INVALID_VARIABLE_NAME');
        $this->send([], [], 'mk_'.str_repeat('z', 40))->assertStatus(401);
        $this->postJson('/api/v1/transactional/send', [])->assertStatus(401);
        Queue::assertNothingPushed();
    }

    public function test_temporary_errors_are_retried_and_rejected_addresses_fail_for_good(): void
    {
        Queue::fake();
        $service = app(TransactionalEmailService::class);
        $id = $this->send()->assertStatus(202)->json('data.id');
        $message = EmailTransactionalMessage::where('public_id', $id)->firstOrFail();

        $this->failWith = new EmailTransportException('Throttled', EmailTransportException::KIND_RETRYABLE, 'ThrottlingException');
        try {
            $service->deliver($message);
            $this->fail('A temporary error must be re-thrown so the queue retries.');
        } catch (EmailTransportException) {
        }
        $message->refresh();
        $this->assertSame('queued', $message->status);
        $this->assertSame(1, $message->attempts);
        $this->assertNotNull($message->html); // still needed for the retry

        $this->failWith = new EmailTransportException('Address rejected', EmailTransportException::KIND_RECIPIENT, 'MessageRejected');
        $service->deliver($message);
        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertSame('MessageRejected', $message->error_code);
        $this->assertNull($message->html);
    }

    public function test_a_paused_domain_refuses_api_sending(): void
    {
        Queue::fake();
        $this->domain->update(['paused_at' => now(), 'pause_reason' => 'High bounce rate']);

        $this->send()->assertStatus(423)->assertJsonPath('code', 'DOMAIN_PAUSED');
        Queue::assertNothingPushed();
        $this->assertSame(0, EmailTransactionalMessage::count() - EmailTransactionalMessage::where('api_key_id', '!=', $this->apiKey->id)->count());
    }

    public function test_the_domain_daily_limit_is_enforced_across_keys(): void
    {
        Queue::fake();
        $this->domain->update(['daily_limit' => 2]);

        $this->send(['to' => 'a@example.com'])->assertStatus(202);
        $this->send(['to' => 'b@example.com'])->assertStatus(202);
        $this->send(['to' => 'c@example.com'])->assertStatus(429)->assertJsonPath('code', 'DOMAIN_DAILY_LIMIT_REACHED')->assertJsonPath('limit', 2);
    }

    public function test_cc_and_bcc_are_sent_in_the_same_email_and_bounced_addresses_are_skipped(): void
    {
        config(['queue.default' => 'sync']);
        EmailSuppression::create(['email' => 'old@example.com', 'reason' => 'bounce']);

        $response = $this->send(['cc' => ['Boss@Example.com', 'old@example.com', 'doctor@example.com'], 'bcc' => ['audit@example.com']])
            ->assertStatus(202)->assertJsonPath('data.dropped_recipients', ['old@example.com']);

        $this->assertCount(1, $this->sent);
        $this->assertSame(['boss@example.com'], $this->sent[0]->cc); // duplicate of "to" and the bounced address are gone
        $this->assertSame(['audit@example.com'], $this->sent[0]->bcc);
        $this->assertSame('sent', EmailTransactionalMessage::where('public_id', $response->json('data.id'))->value('status'));
    }

    public function test_attachments_are_stored_until_sent_then_deleted(): void
    {
        Queue::fake();
        $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
        $id = $this->send(['attachments' => [['filename' => 'invoice 12.pdf', 'content' => base64_encode($pdf)]]])->assertStatus(202)->json('data.id');

        $message = EmailTransactionalMessage::where('public_id', $id)->firstOrFail();
        $this->assertSame('invoice 12.pdf', $message->attachments[0]['name']);
        $this->assertSame('application/pdf', $message->attachments[0]['type']);
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($message->attachments[0]['path']);

        config(['queue.default' => 'sync']);
        app(TransactionalEmailService::class)->deliver($message->fresh());

        $this->assertSame($pdf, $this->sent[0]->attachments[0]['content']);
        $this->assertSame('invoice 12.pdf', $this->sent[0]->attachments[0]['name']);
        \Illuminate\Support\Facades\Storage::disk('local')->assertMissing($message->attachments[0]['path']);
        $this->assertNull($message->fresh()->attachments);
    }

    public function test_bad_attachments_are_rejected(): void
    {
        Queue::fake();
        $this->send(['attachments' => [['filename' => 'a.pdf', 'content' => '***not base64***']]])->assertStatus(422)->assertJsonPath('code', 'INVALID_ATTACHMENT');
        $this->send(['attachments' => [['filename' => 'virus.exe', 'content' => base64_encode('x')]]])->assertStatus(422)->assertJsonPath('code', 'ATTACHMENT_TYPE_NOT_ALLOWED');

        config(['email_marketing.transactional.attachment_max_bytes' => 10]);
        $this->send(['attachments' => [['filename' => 'big.txt', 'content' => base64_encode(str_repeat('a', 50))]]])->assertStatus(422)->assertJsonPath('code', 'ATTACHMENTS_TOO_LARGE');
        Queue::assertNothingPushed();
    }

    public function test_a_failed_message_also_deletes_its_attachment_files(): void
    {
        Queue::fake();
        $this->failWith = new EmailTransportException('Bad address', EmailTransportException::KIND_RECIPIENT, 'MessageRejected');
        $id = $this->send(['attachments' => [['filename' => 'a.txt', 'content' => base64_encode('hello')]]])->assertStatus(202)->json('data.id');
        $message = EmailTransactionalMessage::where('public_id', $id)->firstOrFail();
        $path = $message->attachments[0]['path'];

        app(TransactionalEmailService::class)->deliver($message);

        $this->assertSame('failed', $message->fresh()->status);
        \Illuminate\Support\Facades\Storage::disk('local')->assertMissing($path);
    }
}
