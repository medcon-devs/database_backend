<?php

namespace App\Services\Email;

interface EmailTransport
{
    /**
     * Send one message and return the provider message id.
     *
     * @throws EmailTransportException
     */
    public function send(EmailMessage $message): string;

    /**
     * Send several messages concurrently. Never throws: each key maps to the provider
     * message id (string) or the EmailTransportException for that message.
     *
     * @param  array<int|string, EmailMessage>  $messages
     * @return array<int|string, string|EmailTransportException>
     */
    public function sendBatch(array $messages): array;
}
