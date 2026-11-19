<?php

namespace App\Services\Email;

use App\Jobs\SendTransactionalEmail;
use App\Models\EmailApiKey;
use App\Models\EmailDomain;
use App\Models\EmailSenderProfile;
use App\Models\EmailSuppression;
use App\Models\EmailTemplate;
use App\Models\EmailTransactionalMessage;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Accepts one email from another system, queues it, and later hands it to the transport. */
class TransactionalEmailService
{
    /** Suppression reasons that block transactional mail. "unsubscribed" only concerns marketing. */
    private const BLOCKING_REASONS = [EmailSuppression::REASON_BOUNCE, EmailSuppression::REASON_COMPLAINT, EmailSuppression::REASON_MANUAL];

    public function __construct(private EmailVariableService $variables, private EmailComposer $composer, private EmailTransport $transport) {}

    /**
     * Validates, stores and queues a message.
     *
     * @param  array<string, mixed>  $input  already validated request fields
     * @return array{0: EmailTransactionalMessage, 1: bool}  the message and whether it already existed (idempotent replay)
     *
     * @throws TransactionalException
     */
    public function submit(EmailApiKey $key, array $input, ?string $idempotencyKey): array
    {
        if (! config('email_marketing.transactional.enabled')) {
            throw new TransactionalException('TRANSACTIONAL_DISABLED', 'Sending through the API is turned off on this server.', 503);
        }

        if ($idempotencyKey !== null && ($existing = $this->existing($key, $idempotencyKey))) {
            return [$existing, true];
        }

        $from = mb_strtolower($input['from']);
        $to = mb_strtolower($input['to']);
        $domain = $this->allowedDomain($key, $from);
        if ($domain->isPaused()) {
            throw new TransactionalException('DOMAIN_PAUSED', 'Sending from '.$domain->domain.' is paused: '.($domain->pause_reason ?: 'paused by an administrator.'), 423);
        }
        $this->assertRecipient($to);

        [$subject, $html] = $this->render($input);
        $payload = [
            'api_key_id' => $key->id,
            'domain_id' => $domain->id,
            'from_name' => $this->singleLine($input['from_name'] ?? '') ?: $this->defaultFromName($from),
            'from_email' => $from,
            'reply_to' => $input['reply_to'] ?? null,
            'to_email' => $to,
            'subject' => $subject,
            'html' => $html,
            'text' => ($input['text'] ?? null) ?: $this->composer->toText($html),
            'reference' => $input['reference'] ?? null,
            'idempotency_key' => $idempotencyKey,
            'status' => EmailTransactionalMessage::STATUS_QUEUED,
        ];

        try {
            $message = DB::transaction(function () use ($key, $payload) {
                // Lock the key so two parallel requests cannot both slip under the daily limit.
                $locked = EmailApiKey::lockForUpdate()->findOrFail($key->id);
                $today = EmailTransactionalMessage::where('api_key_id', $locked->id)->where('created_at', '>=', now()->startOfDay())->count();
                if ($today >= $locked->daily_limit) {
                    throw new TransactionalException('DAILY_LIMIT_REACHED', 'This API key reached its daily email limit.', 429, ['limit' => $locked->daily_limit]);
                }

                $domainLimit = EmailDomain::whereKey($payload['domain_id'])->value('daily_limit');
                if ($domainLimit !== null
                    && EmailTransactionalMessage::where('domain_id', $payload['domain_id'])->where('created_at', '>=', now()->startOfDay())->count() >= $domainLimit) {
                    throw new TransactionalException('DOMAIN_DAILY_LIMIT_REACHED', 'This domain reached its daily email limit.', 429, ['limit' => (int) $domainLimit]);
                }

                return EmailTransactionalMessage::create($payload);
            });
        } catch (QueryException $exception) {
            // Two identical requests raced on the same idempotency key: return the winner.
            if ($idempotencyKey !== null && ($existing = $this->existing($key, $idempotencyKey))) {
                return [$existing, true];
            }
            throw $exception;
        }

        SendTransactionalEmail::dispatch($message->id)->onQueue(config('email_marketing.transactional.queue'));

        return [$message, false];
    }

    /**
     * Sends a queued message. Returns normally when it is finished (sent or failed for good);
     * throws EmailTransportException when it should be retried.
     */
    public function deliver(EmailTransactionalMessage $message): void
    {
        if ($message->status !== EmailTransactionalMessage::STATUS_QUEUED) {
            return; // already handled (duplicate job)
        }
        $message->increment('attempts');

        try {
            $providerId = $this->transport->send(new EmailMessage(
                fromName: (string) $message->from_name,
                fromEmail: $message->from_email,
                to: $message->to_email,
                replyTo: $message->reply_to,
                subject: $message->subject,
                html: (string) $message->html,
                text: (string) $message->text,
                headers: [],
                tags: ['transactional_id' => $message->public_id],
            ));
        } catch (EmailTransportException $exception) {
            if ($exception->isRetryable() || $exception->kind === EmailTransportException::KIND_QUOTA) {
                $message->update(['error_code' => $exception->providerCode, 'error' => mb_substr($exception->getMessage(), 0, 1000)]);
                throw $exception;
            }
            $this->markFailed($message, $exception->providerCode, $exception->getMessage());

            return;
        }

        $message->update([
            'status' => EmailTransactionalMessage::STATUS_SENT,
            'provider_message_id' => $providerId,
            'sent_at' => now(),
            'error_code' => null,
            'error' => null,
            // Erase the body once it is out of our hands.
            'html' => null,
            'text' => null,
        ]);
    }

    public function markFailed(EmailTransactionalMessage $message, ?string $code, string $error): void
    {
        $message->update([
            'status' => EmailTransactionalMessage::STATUS_FAILED,
            'error_code' => $code,
            'error' => mb_substr($error, 0, 1000),
            'html' => null,
            'text' => null,
        ]);
    }

    private function existing(EmailApiKey $key, string $idempotencyKey): ?EmailTransactionalMessage
    {
        return EmailTransactionalMessage::where('api_key_id', $key->id)->where('idempotency_key', $idempotencyKey)->first();
    }

    /** The sender must be on a verified domain this key is attached to. */
    private function allowedDomain(EmailApiKey $key, string $from): EmailDomain
    {
        $name = (string) substr(strrchr($from, '@') ?: '', 1);
        $domain = $key->domains()->where('domain', $name)->first();
        if (! $domain || ! $domain->isVerified()) {
            throw new TransactionalException('SENDER_DOMAIN_NOT_ALLOWED', 'This API key cannot send from '.($name ?: 'that address').'.', 403);
        }

        return $domain;
    }

    private function assertRecipient(string $to): void
    {
        $allowlist = config('email_marketing.recipient_allowlist', []);
        if ($allowlist) {
            $domain = '@'.substr(strrchr($to, '@') ?: '', 1);
            $ok = false;
            foreach ($allowlist as $entry) {
                $ok = $ok || $entry === $to || ($entry !== '' && $entry[0] === '@' && $entry === $domain);
            }
            if (! $ok) {
                throw new TransactionalException('RECIPIENT_NOT_ALLOWED', 'This server only sends to approved test recipients right now.', 422);
            }
        }
        if (EmailSuppression::where('email', $to)->whereIn('reason', self::BLOCKING_REASONS)->exists()) {
            throw new TransactionalException('RECIPIENT_SUPPRESSED', 'This address bounced or complained before, so it is blocked.', 422);
        }
    }

    /** @return array{0: string, 1: string} subject and html with every {{variable}} filled in */
    private function render(array $input): array
    {
        $subject = (string) ($input['subject'] ?? '');
        $html = (string) ($input['html'] ?? '');
        if (! empty($input['template_id'])) {
            $template = EmailTemplate::find($input['template_id']);
            if (! $template) {
                throw new TransactionalException('TEMPLATE_NOT_FOUND', 'The template does not exist.', 422);
            }
            $html = $template->html;
            $subject = $subject !== '' ? $subject : $template->subject;
        }

        $values = collect($input['variables'] ?? [])->map(fn ($value) => (string) $value)->all();
        $missing = array_values(array_diff($this->variables->extract($subject, $html), array_keys($values)));
        if ($missing) {
            throw new TransactionalException('MISSING_VARIABLES', 'Send a value for every {{variable}} used: '.implode(', ', $missing).'.', 422, ['missing' => $missing]);
        }

        $subject = $this->singleLine($this->variables->apply($subject, $values, false));
        $html = preg_replace('#<script\b[^>]*>.*?</script\s*>#is', '', $this->variables->apply($html, $values, true)) ?? '';
        if ($subject === '' || trim(strip_tags($html)) === '' && ! preg_match('/<img\b/i', $html)) {
            throw new TransactionalException('CONTENT_INCOMPLETE', 'The email needs a subject and some content.', 422);
        }

        return [$subject, $html];
    }

    private function defaultFromName(string $from): string
    {
        return EmailSenderProfile::where('from_email', $from)->value('from_name') ?: (string) config('email_marketing.from_name');
    }

    private function singleLine(string $value): string
    {
        return trim(preg_replace('/[\r\n\t]+/', ' ', $value) ?? '');
    }
}
