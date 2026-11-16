<?php

namespace App\Services\Email;

use RuntimeException;
use Throwable;

/**
 * A sending failure classified by what the caller should do next.
 */
class EmailTransportException extends RuntimeException
{
    /** Temporary (throttling, network, 5xx): retry the same message later. */
    public const KIND_RETRYABLE = 'retryable';

    /** Daily quota reached: pause the campaign until the quota resets. */
    public const KIND_QUOTA = 'quota';

    /** Account/sender problem (sending paused, unverified sender): stop the whole campaign. */
    public const KIND_FATAL = 'fatal';

    /** This address/message was rejected: mark only this recipient as failed. */
    public const KIND_RECIPIENT = 'recipient';

    public function __construct(
        string $message,
        public readonly string $kind,
        public readonly ?string $providerCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function isRetryable(): bool
    {
        return $this->kind === self::KIND_RETRYABLE;
    }
}
