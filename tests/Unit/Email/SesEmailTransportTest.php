<?php

namespace Tests\Unit\Email;

use App\Services\Email\EmailMessage;
use App\Services\Email\EmailTransportException;
use App\Services\Email\SesEmailTransport;
use Aws\Command;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\SesV2\SesV2Client;
use Tests\TestCase;

/** Uses the AWS SDK MockHandler: no request ever leaves the machine. */
class SesEmailTransportTest extends TestCase
{
    private function transport(MockHandler $mock): SesEmailTransport
    {
        return new SesEmailTransport(new SesV2Client([
            'version' => '2019-09-27',
            'region' => 'eu-north-1',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => $mock,
            // The SDK retries throttling/5xx by itself; disable it to observe one response.
            'retries' => 0,
        ]));
    }

    private function message(string $fromName = 'Medcon Events'): EmailMessage
    {
        return new EmailMessage(
            fromName: $fromName, fromEmail: 'no-reply@medcon-me.com', to: 'ali@example.test',
            replyTo: 'events@medcon-me.com', subject: 'We are live', html: '<p>Hi</p>', text: 'Hi',
            headers: ['List-Unsubscribe' => '<https://api.example.test/u/tok>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'],
            tags: ['campaign_id' => '7', 'recipient_id' => '91'],
        );
    }

    private function awsError(string $code, int $status): callable
    {
        return fn (Command $command) => new AwsException('failed', $command, ['code' => $code, 'message' => $code, 'response' => new \GuzzleHttp\Psr7\Response($status)]);
    }

    public function test_it_builds_the_ses_request_and_returns_the_message_id(): void
    {
        config(['email_marketing.configuration_set' => 'my-first-configuration-set']);
        $mock = new MockHandler([new Result(['MessageId' => 'ses-123'])]);

        $this->assertSame('ses-123', $this->transport($mock)->send($this->message()));

        $request = $mock->getLastCommand()->toArray();
        $this->assertSame('"Medcon Events" <no-reply@medcon-me.com>', $request['FromEmailAddress']);
        $this->assertSame(['ali@example.test'], $request['Destination']['ToAddresses']);
        $this->assertSame(['events@medcon-me.com'], $request['ReplyToAddresses']);
        $this->assertSame('my-first-configuration-set', $request['ConfigurationSetName']);
        $this->assertSame('We are live', $request['Content']['Simple']['Subject']['Data']);
        $this->assertSame([
            ['Name' => 'List-Unsubscribe', 'Value' => '<https://api.example.test/u/tok>'],
            ['Name' => 'List-Unsubscribe-Post', 'Value' => 'List-Unsubscribe=One-Click'],
        ], $request['Content']['Simple']['Headers']);
        $this->assertSame([['Name' => 'campaign_id', 'Value' => '7'], ['Name' => 'recipient_id', 'Value' => '91']], $request['EmailTags']);
    }

    public function test_non_ascii_sender_names_are_mime_encoded(): void
    {
        $mock = new MockHandler([new Result(['MessageId' => 'x'])]);
        $this->transport($mock)->send($this->message('ميدكون'));

        $this->assertSame('=?UTF-8?B?'.base64_encode('ميدكون').'?= <no-reply@medcon-me.com>', $mock->getLastCommand()['FromEmailAddress']);
    }

    /** @dataProvider errorKinds */
    public function test_errors_are_classified(string $code, int $status, string $kind): void
    {
        $mock = new MockHandler([$this->awsError($code, $status)]);

        try {
            $this->transport($mock)->send($this->message());
            $this->fail('Expected an EmailTransportException.');
        } catch (EmailTransportException $exception) {
            $this->assertSame($kind, $exception->kind);
            $this->assertSame($code, $exception->providerCode);
        }
    }

    public static function errorKinds(): array
    {
        return [
            'throttled' => ['TooManyRequestsException', 429, EmailTransportException::KIND_RETRYABLE],
            'daily quota' => ['LimitExceededException', 400, EmailTransportException::KIND_QUOTA],
            'sending paused' => ['SendingPausedException', 400, EmailTransportException::KIND_FATAL],
            'rejected message' => ['MessageRejected', 400, EmailTransportException::KIND_RECIPIENT],
            'server error' => ['InternalFailure', 500, EmailTransportException::KIND_RETRYABLE],
        ];
    }
}
