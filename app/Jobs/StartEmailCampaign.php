<?php

namespace App\Jobs;

use App\Services\Email\EmailCampaignSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Builds the recipient snapshot of a campaign and queues its batches. */
class StartEmailCampaign implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public int $timeout = 85;

    public function __construct(public int $campaignId) {}

    public function handle(EmailCampaignSender $sender): void
    {
        $sender->start($this->campaignId);
    }
}
