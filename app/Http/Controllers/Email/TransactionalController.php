<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Concerns\EmailApiResponses;
use App\Http\Controllers\Controller;
use App\Models\EmailSenderProfile;
use App\Models\EmailTransactionalMessage;
use App\Services\Email\TransactionalEmailService;
use App\Services\Email\TransactionalException;
use Illuminate\Http\Request;

/** Endpoints for OTHER systems, authenticated with an email API key (no user login). */
class TransactionalController extends Controller
{
    use EmailApiResponses;

    /** Lets a system check its key and see what it may send from. */
    public function ping(Request $request)
    {
        $key = $request->attributes->get('email_api_key');
        $domainIds = $key->domains()->where('status', 'verified')->pluck('email_domains.id');
        $senders = EmailSenderProfile::whereIn('domain_id', $domainIds)->orderBy('from_email')->get(['name', 'from_name', 'from_email', 'reply_to']);

        return $this->ok([
            'key' => ['name' => $key->name, 'prefix' => $key->key_prefix, 'expires_at' => $key->expires_at?->toIso8601String()],
            'domains' => $key->domains()->where('status', 'verified')->pluck('domain')->values(),
            'senders' => $senders,
            'limits' => ['per_minute' => $key->per_minute_limit, 'per_day' => $key->daily_limit],
        ], 'API key is valid.');
    }

    /**
     * Queues one email. Answers 202 when accepted (delivery happens in the background) and 200 with
     * "duplicate": true when the same Idempotency-Key was already accepted.
     */
    public function send(Request $request, TransactionalEmailService $service)
    {
        $input = $request->validate([
            'from' => ['required', 'string', 'email:rfc', 'max:190'],
            'to' => ['required', 'string', 'email:rfc', 'max:190'],
            'cc' => ['nullable', 'array', 'max:'.config('email_marketing.transactional.max_cc')],
            'cc.*' => ['required', 'string', 'email:rfc', 'max:190'],
            'bcc' => ['nullable', 'array', 'max:'.config('email_marketing.transactional.max_cc')],
            'bcc.*' => ['required', 'string', 'email:rfc', 'max:190'],
            'attachments' => ['nullable', 'array', 'max:'.config('email_marketing.transactional.max_attachments')],
            'attachments.*.filename' => ['required', 'string', 'max:150'],
            'attachments.*.content' => ['required', 'string'], // base64
            'attachments.*.content_type' => ['nullable', 'string', 'max:100', 'regex:/^[\w.+-]+\/[\w.+-]+$/'],
            'from_name' => ['nullable', 'string', 'max:150'],
            'reply_to' => ['nullable', 'string', 'email:rfc', 'max:190'],
            'template_id' => ['nullable', 'integer'],
            'subject' => ['required_without:template_id', 'nullable', 'string', 'max:255'],
            'html' => ['required_without:template_id', 'nullable', 'string', 'max:500000'],
            'text' => ['nullable', 'string', 'max:200000'],
            'variables' => ['nullable', 'array', 'max:50'],
            'variables.*' => ['nullable', 'max:2000'],
            'reference' => ['nullable', 'string', 'max:100'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);
        foreach (array_keys($input['variables'] ?? []) as $name) {
            if (! preg_match('/^[A-Za-z0-9_.-]{1,60}$/', (string) $name)) {
                return $this->failure('INVALID_VARIABLE_NAME', 'Variable names may only use letters, digits, "_", "." and "-".', 422);
            }
        }
        foreach ($input['variables'] ?? [] as $value) {
            if (is_array($value) || is_object($value)) {
                return $this->failure('INVALID_VARIABLE_VALUE', 'Variable values must be text or numbers.', 422);
            }
        }

        $idempotencyKey = $request->header('Idempotency-Key') ?: ($input['idempotency_key'] ?? null);
        if ($idempotencyKey !== null && mb_strlen($idempotencyKey) > 100) {
            return $this->failure('INVALID_IDEMPOTENCY_KEY', 'The Idempotency-Key is too long (100 characters at most).', 422);
        }

        try {
            [$message, $duplicate, $dropped] = $service->submit($request->attributes->get('email_api_key'), $input, $idempotencyKey);
        } catch (TransactionalException $exception) {
            return $this->failure($exception->errorCode, $exception->getMessage(), $exception->status, $exception->extra);
        }

        return $this->ok($this->describe($message) + ['duplicate' => $duplicate] + ($dropped ? ['dropped_recipients' => $dropped] : []), $duplicate ? 'This request was already accepted.' : 'Email accepted for sending.', $duplicate ? 200 : 202);
    }

    /** A system may only read messages sent with its own key. */
    public function show(Request $request, string $publicId)
    {
        $message = EmailTransactionalMessage::where('public_id', $publicId)
            ->where('api_key_id', $request->attributes->get('email_api_key')->id)->first();
        if (! $message) {
            return $this->failure('MESSAGE_NOT_FOUND', 'No message with this id was sent with this key.', 404);
        }

        return $this->ok($this->describe($message) + [
            'subject' => $message->subject,
            'sent_at' => $message->sent_at?->toIso8601String(),
            'delivered_at' => $message->delivered_at?->toIso8601String(),
            'bounced_at' => $message->bounced_at?->toIso8601String(),
            'complained_at' => $message->complained_at?->toIso8601String(),
            'bounce_type' => $message->bounce_type,
            'error_code' => $message->error_code,
            'error' => $message->error,
        ], 'Message retrieved successfully.');
    }

    private function describe(EmailTransactionalMessage $message): array
    {
        return [
            'id' => $message->public_id,
            'status' => $message->status,
            'from' => $message->from_email,
            'to' => $message->to_email,
            'reference' => $message->reference,
        ];
    }
}
