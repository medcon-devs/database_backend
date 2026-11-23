<?php

namespace App\Services\Email;

/** A fully rendered email for one recipient, ready to hand to a transport. */
final class EmailMessage
{
    /**
     * @param  array<string, string>  $headers  extra MIME headers (List-Unsubscribe, ...)
     * @param  array<string, string>  $tags  provider tags (campaign/recipient ids) echoed back in SES events
     * @param  array<string, string>  $mergeValues  resolved placeholder values (audit)
     */
    public function __construct(
        public readonly string $fromName,
        public readonly string $fromEmail,
        public readonly string $to,
        public readonly ?string $replyTo,
        public readonly string $subject,
        public readonly string $html,
        public readonly string $text,
        public readonly array $headers = [],
        public readonly array $tags = [],
        public readonly array $mergeValues = [],
        public readonly array $cc = [],
        public readonly array $bcc = [],
        /** @var list<array{name: string, type: string, content: string}> raw file bytes */
        public readonly array $attachments = [],
    ) {}
}
