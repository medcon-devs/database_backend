<?php

namespace App\Services\Email;

use Aws\Sns\Message;
use Aws\Sns\MessageValidator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Verifies that an SNS HTTP POST really comes from Amazon (official AWS validator:
 * certificate host must be sns.<region>.amazonaws.com, signature v1/v2 checked),
 * and that it belongs to one of our configured topics.
 */
class SnsMessageVerifier
{
    private MessageValidator $validator;

    public function __construct(?MessageValidator $validator = null)
    {
        $this->validator = $validator ?? new MessageValidator(function (string $url) {
            // Amazon's signing certificates rarely change; avoid one HTTPS call per event.
            return Cache::remember('sns-cert:'.sha1($url), now()->addDay(), function () use ($url) {
                $response = Http::timeout(10)->get($url);

                return $response->successful() ? $response->body() : '';
            });
        });
    }

    /**
     * @return array<string, mixed> the verified SNS envelope
     *
     * @throws \InvalidArgumentException when the payload is not a usable SNS message
     * @throws \Aws\Sns\Exception\InvalidSnsMessageException when the signature is invalid
     */
    public function verify(string $rawBody): array
    {
        $data = json_decode($rawBody, true);
        if (! is_array($data)) {
            throw new \InvalidArgumentException('The request body is not valid JSON.');
        }
        $message = new Message($data);
        $this->validator->validate($message);

        $allowedTopics = config('email_marketing.sns_topic_arns', []);
        if ($allowedTopics !== [] && ! in_array($data['TopicArn'] ?? '', $allowedTopics, true)) {
            throw new \InvalidArgumentException('Unexpected SNS topic.');
        }

        return $data;
    }
}
