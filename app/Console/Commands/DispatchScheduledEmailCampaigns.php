<?php

namespace App\Console\Commands;

use App\Services\Email\EmailCampaignSender;
use Illuminate\Console\Command;

class DispatchScheduledEmailCampaigns extends Command
{
    protected $signature = 'email:dispatch-scheduled-campaigns';

    protected $description = 'Start email campaigns whose scheduled time has arrived and recover interrupted sends';

    public function handle(EmailCampaignSender $sender): int
    {
        $started = $sender->dispatchDue();
        $recovered = $sender->recoverStuck();
        if ($started || $recovered) {
            $this->info("Started {$started} campaign(s); marked {$recovered} interrupted recipient(s) as failed.");
        }

        return self::SUCCESS;
    }
}
