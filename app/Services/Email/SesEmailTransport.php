<?php

namespace App\Services\Email;

use Aws\Exception\AwsException;
use Aws\SesV2\SesV2Client;
use GuzzleHttp\Promise\Utils;
use Throwable;

/** Sends through Amazon SES API v2 (SendEmail, simple content with custom headers). */
class SesEmailTransport implements EmailTransport
{
    private const RETRYABLE_CODES = ['TooManyRequestsException', 'ThrottlingException', 'Throttling', 'ServiceUnavailable', 'InternalFailure'];

    private const QUOTA_CODES = ['LimitExceededException'];

    private const FATAL_CODES = [
        'AccountSuspendedException', 'SendingPausedException', 'MailFromDomainNotVerifiedException',
        'NotFoundException', 'AccessDeniedException', 'UnrecognizedClientException',
        'InvalidClientTokenId', 'SignatureDoesNotMatch',
    ];

    public function __construct(private SesV2Client $client) {}

    public function send(EmailMessage $message): string
    {
        try {
            $result = $this->client->sendEmail($this->request($message));
        } catch (AwsException $exception) {
            throw $this->classify($exception);
        } catch (Throwable $exception) {
            // Connection problems and timeouts are temporary.
            throw new EmailTransportException($exception->getMessage(), EmailTransportException::KIND_RETRYABLE, null, $exception);
        }

        return (string) $result['MessageId'];
    }

    public function sendBatch(array $messages): array
    {
        $promises = [];
        foreach ($messages as $key => $message) {
            $promises[$key] = $this->client->sendEmailAsync($this->request($message));
        }

        $results = [];
        foreach (Utils::settle($promises)->wait() as $key => $outcome) {
            if ($outcome['state'] === 'fulfilled') {
                $results[$key] = (string) $outcome['value']['MessageId'];
            } elseif ($outcome['reason'] instanceof AwsException) {
                $results[$key] = $this->classify($outcome['reason']);
            } else {
                $reason = $outcome['reason'];
                $results[$key] = new EmailTransportException(
                    $reason instanceof Throwable ? $reason->getMessage() : 'Unknown sending error.',
                    EmailTransportException::KIND_RETRYABLE,
                    null,
                    $reason instanceof Throwable ? $reason : null,
                );
            }
        }

        return $results;
    }

    private function request(EmailMessage $message): array
    {
        $request = [
            'FromEmailAddress' => $this->formatAddress($message->fromName, $message->fromEmail),
            'Destination' => ['ToAddresses' => [$message->to]],
            'Content' => [
                'Simple' => [
                    'Subject' => ['Data' => $message->subject, 'Charset' => 'UTF-8'],
                    'Body' => [
                        'Html' => ['Data' => $message->html, 'Charset' => 'UTF-8'],
                        'Text' => ['Data' => $message->text, 'Charset' => 'UTF-8'],
                    ],
                    'Headers' => collect($message->headers)
                        ->map(fn (string $value, string $name) => ['Name' => $name, 'Value' => $value])
                        ->values()->all(),
                ],
            ],
            'EmailTags' => collect($message->tags)
                ->map(fn (string $value, string $name) => ['Name' => $name, 'Value' => $this->tagValue($value)])
                ->values()->all(),
        ];
        if ($message->cc) {
            $request['Destination']['CcAddresses'] = array_values($message->cc);
        }
        if ($message->bcc) {
            $request['Destination']['BccAddresses'] = array_values($message->bcc);
        }
        if ($message->attachments) {
            $request['Content']['Simple']['Attachments'] = array_map(fn (array $file) => [
                'FileName' => $file['name'],
                'ContentType' => $file['type'],
                'ContentDisposition' => 'ATTACHMENT',
                'RawContent' => $file['content'], // the SDK base64-encodes blobs itself
            ], $message->attachments);
        }
        if ($message->replyTo) {
            $request['ReplyToAddresses'] = [$message->replyTo];
        }
        if ($configurationSet = $this->configurationSetFor($message->fromEmail)) {
            $request['ConfigurationSetName'] = $configurationSet;
        }

        return $request;
    }

    /** The sender domain's own configuration set when it has one, else the global one. */
    private function configurationSetFor(string $fromEmail): ?string
    {
        $name = mb_strtolower((string) substr(strrchr($fromEmail, '@') ?: '', 1));
        $own = $name === '' ? null : \Illuminate\Support\Facades\Cache::remember('email-domain-config-set:'.$name, 300, fn () => (string) \App\Models\EmailDomain::where('domain', $name)->value('configuration_set'));

        return $own ?: (config('email_marketing.configuration_set') ?: null);
    }

    private function classify(AwsException $exception): EmailTransportException
    {
        $code = (string) ($exception->getAwsErrorCode() ?? '');
        $status = (int) ($exception->getStatusCode() ?? 0);
        $message = (string) ($exception->getAwsErrorMessage() ?: $exception->getMessage());

        $kind = match (true) {
            in_array($code, self::RETRYABLE_CODES, true), $status === 429, $status >= 500 => EmailTransportException::KIND_RETRYABLE,
            in_array($code, self::QUOTA_CODES, true) => EmailTransportException::KIND_QUOTA,
            in_array($code, self::FATAL_CODES, true), $status === 401, $status === 403 => EmailTransportException::KIND_FATAL,
            default => EmailTransportException::KIND_RECIPIENT,
        };

        return new EmailTransportException($message, $kind, $code ?: null, $exception);
    }

    /** "Display Name" <address>, RFC 2047-encoded when the name is not plain ASCII. */
    private function formatAddress(string $name, string $email): string
    {
        $name = trim($name);
        if ($name === '') {
            return $email;
        }
        if (preg_match('/[^\x20-\x7E]/', $name)) {
            return '=?UTF-8?B?'.base64_encode($name).'?= <'.$email.'>';
        }

        return '"'.addcslashes($name, '"\\').'" <'.$email.'>';
    }

    /** SES tag values allow only letters, digits, "_", "-", "." and "@". */
    private function tagValue(string $value): string
    {
        return substr(preg_replace('/[^A-Za-z0-9_\-.@]/', '_', $value) ?? '', 0, 256);
    }
}
