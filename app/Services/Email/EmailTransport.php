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
}
