<?php

namespace Tests\Unit\Email;

use App\Services\Email\SnsMessageVerifier;
use Aws\Sns\Exception\InvalidSnsMessageException;
use Aws\Sns\Message;
use Aws\Sns\MessageValidator;
use Tests\TestCase;

/** Real signature verification with a throw-away key pair (no network). */
class SnsMessageVerifierTest extends TestCase
{
    private const CERT_URL = 'https://sns.eu-north-1.amazonaws.com/SimpleNotificationService-test.pem';

    private string $certificate = '';

    private \OpenSSLAsymmetricKey $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'sns.amazonaws.com'], $this->key, ['digest_alg' => 'sha256']);
        openssl_x509_export(openssl_csr_sign($csr, null, $this->key, 1, ['digest_alg' => 'sha256']), $this->certificate);
        config(['email_marketing.sns_topic_arns' => ['arn:aws:sns:eu-north-1:123456789012:ses-events']]);
    }

    private function verifier(): SnsMessageVerifier
    {
        // The cert client is only reached for URLs that pass the AWS host check.
        return new SnsMessageVerifier(new MessageValidator(fn (string $url) => $this->certificate));
    }

    private function signed(array $overrides = []): array
    {
        $message = array_merge([
            'Type' => 'Notification',
            'MessageId' => 'm-1',
            'TopicArn' => 'arn:aws:sns:eu-north-1:123456789012:ses-events',
            'Message' => json_encode(['eventType' => 'Delivery', 'mail' => ['messageId' => 'ses-1']]),
            'Timestamp' => '2026-11-16T10:00:00.000Z',
            'SignatureVersion' => '2',
            'SigningCertURL' => self::CERT_URL,
        ], $overrides);
        $toSign = (new MessageValidator())->getStringToSign(new Message($message + ['Signature' => 'x']));
        openssl_sign($toSign, $signature, $this->key, OPENSSL_ALGO_SHA256);
        $message['Signature'] = base64_encode($signature);

        return $message;
    }

    public function test_a_correctly_signed_message_is_accepted(): void
    {
        $this->assertSame('m-1', $this->verifier()->verify(json_encode($this->signed()))['MessageId']);
    }

    public function test_a_tampered_message_is_rejected(): void
    {
        $message = $this->signed();
        $message['Message'] = json_encode(['eventType' => 'Bounce', 'bounce' => ['bounceType' => 'Permanent']]);

        $this->expectException(InvalidSnsMessageException::class);
        $this->verifier()->verify(json_encode($message));
    }

    public function test_a_certificate_outside_amazon_is_rejected(): void
    {
        $this->expectException(InvalidSnsMessageException::class);
        $this->verifier()->verify(json_encode($this->signed(['SigningCertURL' => 'https://attacker.example.com/cert.pem'])));
    }

    public function test_an_unexpected_topic_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->verifier()->verify(json_encode($this->signed(['TopicArn' => 'arn:aws:sns:eu-north-1:999999999999:other'])));
    }
}
