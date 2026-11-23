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
use Illuminate\Support\Facades\Storage;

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
     * @return array{0: EmailTransactionalMessage, 1: bool, 2: list<string>}  the message, whether it already existed (idempotent replay), and cc/bcc addresses that were skipped because they bounced or complained before
     *
     * @throws TransactionalException
     */
    public function submit(EmailApiKey $key, array $input, ?string $idempotencyKey): array
    {
        if (! config('email_marketing.transactional.enabled')) {
            throw new TransactionalException('TRANSACTIONAL_DISABLED', 'Sending through the API is turned off on this server.', 503);
        }

        if ($idempotencyKey !== null && ($existing = $this->existing($key, $idempotencyKey))) {
            return [$existing, true, []];
        }

        $from = mb_strtolower($input['from']);
        $to = mb_strtolower($input['to']);
        $domain = $this->allowedDomain($key, $from);
        if ($domain->isPaused()) {
            throw new TransactionalException('DOMAIN_PAUSED', 'Sending from '.$domain->domain.' is paused: '.($domain->pause_reason ?: 'paused by an administrator.'), 423);
        }
        $this->assertRecipient($to);
        [$cc, $bcc, $dropped] = $this->extraRecipients($input, $to);
        $files = $this->decodeAttachments($input['attachments'] ?? []);

        [$subject, $html] = $this->render($input);
        $payload = [
            'api_key_id' => $key->id,
            'domain_id' => $domain->id,
            'from_name' => $this->singleLine($input['from_name'] ?? '') ?: $this->defaultFromName($from),
            'from_email' => $from,
            'reply_to' => $input['reply_to'] ?? null,
            'to_email' => $to,
            'cc' => $cc ?: null,
            'bcc' => $bcc ?: null,
            'subject' => $subject,
            'html' => $html,
            'text' => ($input['text'] ?? null) ?: $this->composer->toText($html),
            'reference' => $input['reference'] ?? null,
            'idempotency_key' => $idempotencyKey,
            'status' => EmailTransactionalMessage::STATUS_QUEUED,
        ];

        try {
            $message = DB::transaction(function () use ($key, $payload, $files) {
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

                $created = EmailTransactionalMessage::create($payload);
                if ($files) {
                    $created->update(['attachments' => $this->storeAttachments($created, $files)]);
                }

                return $created;
            });
        } catch (QueryException $exception) {
            Storage::disk('local')->deleteDirectory('transactional/'.($payload['public_id'] ?? '_'));
            // Two identical requests raced on the same idempotency key: return the winner.
            if ($idempotencyKey !== null && ($existing = $this->existing($key, $idempotencyKey))) {
                return [$existing, true, []];
            }
            throw $exception;
        }

        SendTransactionalEmail::dispatch($message->id)->onQueue(config('email_marketing.transactional.queue'));

        return [$message, false, $dropped];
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

        $files = [];
        foreach ($message->attachments ?? [] as $file) {
            $content = Storage::disk('local')->get($file['path']);
            if ($content === null) {
                $this->markFailed($message, 'ATTACHMENT_MISSING', 'An attachment file is no longer available on the server.');

                return;
            }
            $files[] = ['name' => $file['name'], 'type' => $file['type'], 'content' => $content];
        }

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
                cc: $message->cc ?? [],
                bcc: $message->bcc ?? [],
                attachments: $files,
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
            'attachments' => null,
        ]);
        $this->deleteFiles($message);
    }

    public function markFailed(EmailTransactionalMessage $message, ?string $code, string $error): void
    {
        $message->update([
            'status' => EmailTransactionalMessage::STATUS_FAILED,
            'error_code' => $code,
            'error' => mb_substr($error, 0, 1000),
            'html' => null,
            'text' => null,
            'attachments' => null,
        ]);
        $this->deleteFiles($message);
    }

    private function deleteFiles(EmailTransactionalMessage $message): void
    {
        Storage::disk('local')->deleteDirectory('transactional/'.$message->public_id);
    }

    /**
     * cc/bcc: lowercase, no duplicates, never the main recipient. Addresses that bounced or complained
     * before are skipped (and reported) instead of failing the whole email.
     *
     * @return array{0: list<string>, 1: list<string>, 2: list<string>} cc, bcc, skipped
     */
    private function extraRecipients(array $input, string $to): array
    {
        $seen = [$to => true];
        $dropped = [];
        $clean = function (array $list) use (&$seen, &$dropped) {
            $out = [];
            foreach ($list as $address) {
                $address = mb_strtolower(trim((string) $address));
                if ($address === '' || isset($seen[$address])) {
                    continue;
                }
                $seen[$address] = true;
                $this->assertAllowed($address);
                if (EmailSuppression::where('email', $address)->whereIn('reason', self::BLOCKING_REASONS)->exists()) {
                    $dropped[] = $address;

                    continue;
                }
                $out[] = $address;
            }

            return $out;
        };

        return [$clean($input['cc'] ?? []), $clean($input['bcc'] ?? []), $dropped];
    }

    /**
     * @param  list<array{filename: string, content: string, content_type?: ?string}>  $attachments
     * @return list<array{name: string, type: string, content: string}>
     */
    private function decodeAttachments(array $attachments): array
    {
        $files = [];
        $total = 0;
        foreach ($attachments as $index => $attachment) {
            $name = preg_replace('/[\x00-\x1F\x7F\/\\:*?"<>|]+/u', '_', trim((string) $attachment['filename'])) ?: 'file';
            if (preg_match('/\.(exe|bat|cmd|com|scr|msi|jar|js|vbs|ps1|dll|lnk|sh|apk|dmg)$/i', $name)) {
                throw new TransactionalException('ATTACHMENT_TYPE_NOT_ALLOWED', "Files of this type cannot be sent: {$name}.", 422);
            }
            $content = base64_decode((string) preg_replace('/\s+/', '', (string) $attachment['content']), true);
            if ($content === false || $content === '') {
                throw new TransactionalException('INVALID_ATTACHMENT', 'Attachment '.($index + 1).' ('.$name.') is empty or is not valid base64.', 422);
            }
            $total += strlen($content);
            if ($total > (int) config('email_marketing.transactional.attachment_max_bytes')) {
                throw new TransactionalException('ATTACHMENTS_TOO_LARGE', 'The attachments are larger than '.round(config('email_marketing.transactional.attachment_max_bytes') / 1048576).' MB in total.', 422);
            }
            $type = $attachment['content_type'] ?? null;
            $files[] = ['name' => mb_substr($name, 0, 150), 'type' => $type ?: ((new \finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: 'application/octet-stream'), 'content' => $content];
        }

        return $files;
    }

    /** Keeps the files on disk until the email is sent (the queue may retry for hours). */
    private function storeAttachments(EmailTransactionalMessage $message, array $files): array
    {
        $meta = [];
        foreach ($files as $index => $file) {
            $path = 'transactional/'.$message->public_id.'/'.$index;
            Storage::disk('local')->put($path, $file['content']);
            $meta[] = ['name' => $file['name'], 'type' => $file['type'], 'size' => strlen($file['content']), 'path' => $path];
        }

        return $meta;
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
        $this->assertAllowed($to);
        if (EmailSuppression::where('email', $to)->whereIn('reason', self::BLOCKING_REASONS)->exists()) {
            throw new TransactionalException('RECIPIENT_SUPPRESSED', 'This address bounced or complained before, so it is blocked.', 422);
        }
    }

    private function assertAllowed(string $to): void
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
