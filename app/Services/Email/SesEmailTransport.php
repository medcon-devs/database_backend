<?php

namespace App\Services\Email;

use Aws\Exception\AwsException;
use Aws\SesV2\SesV2Client;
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
        if ($message->replyTo) {
            $request['ReplyToAddresses'] = [$message->replyTo];
        }
        if ($configurationSet = config('email_marketing.configuration_set')) {
            $request['ConfigurationSetName'] = $configurationSet;
        }

        try {
            $result = $this->client->sendEmail($request);
        } catch (AwsException $exception) {
            throw $this->classify($exception);
        } catch (Throwable $exception) {
            // Connection problems and timeouts are temporary.
            throw new EmailTransportException($exception->getMessage(), EmailTransportException::KIND_RETRYABLE, null, $exception);
        }

        return (string) $result['MessageId'];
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
