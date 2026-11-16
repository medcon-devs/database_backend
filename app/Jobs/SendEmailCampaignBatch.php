<?php

namespace App\Jobs;

use App\Services\Email\EmailCampaignSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Sends up to batch_size recipients. When it runs out of time, hits the daily cap or
 * Amazon's quota, it re-queues itself with a delay instead of failing.
 */
class SendEmailCampaignBatch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Releases count as attempts; a large number lets a capped campaign resume over days. */
    public int $tries = 500;

    public int $maxExceptions = 3;

    public int $backoff = 30;

    public int $timeout = 85;

    /** @param  list<int>  $recipientIds */
    public function __construct(public int $campaignId, public array $recipientIds) {}

    public function handle(EmailCampaignSender $sender): void
    {
        $resumeIn = $sender->processBatch($this->campaignId, $this->recipientIds);
        if ($resumeIn !== null) {
            $this->release($resumeIn);
        }
    }
}
