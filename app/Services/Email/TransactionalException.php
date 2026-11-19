<?php

namespace App\Services\Email;

use RuntimeException;

/** A request to the transactional API that must be answered with a specific error. */
class TransactionalException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status, public readonly array $extra = [])
    {
        parent::__construct($message);
    }
}
