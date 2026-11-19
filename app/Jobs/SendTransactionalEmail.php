<?php

namespace App\Jobs;

use App\Models\EmailTransactionalMessage;
use App\Services\Email\EmailTransportException;
use App\Services\Email\TransactionalEmailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Sends one transactional email. Temporary failures are retried with a growing delay. */
class SendTransactionalEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 30;

    public function __construct(public int $messageId) {}

    public function tries(): int
    {
        return max(1, (int) config('email_marketing.transactional.max_attempts', 6));
    }

    /** Seconds before each retry. */
    public function backoff(): array
    {
        return [10, 30, 120, 300, 900];
    }

    public function handle(TransactionalEmailService $service): void
    {
        $message = EmailTransactionalMessage::find($this->messageId);
        if (! $message) {
            return;
        }
        try {
            $service->deliver($message);
        } catch (EmailTransportException $exception) {
            // Quota problems wait much longer than throttling.
            if ($exception->kind === EmailTransportException::KIND_QUOTA) {
                $this->release(3600);

                return;
            }
            throw $exception;
        }
    }

    /** All retries used up (or an unexpected error): the message is marked failed. */
    public function failed(Throwable $exception): void
    {
        if ($message = EmailTransactionalMessage::find($this->messageId)) {
            if ($message->status === EmailTransactionalMessage::STATUS_QUEUED) {
                app(TransactionalEmailService::class)->markFailed($message, $exception instanceof EmailTransportException ? $exception->providerCode : null, $exception->getMessage());
            }
        }
    }
}
