<?php

namespace App\Console\Commands;

use App\Services\Email\EmailDomainHealthService;
use Illuminate\Console\Command;

class CheckEmailDomainHealth extends Command
{
    protected $signature = 'email:check-domain-health';

    protected $description = 'Pause sending domains whose bounce or complaint rate is too high';

    public function handle(EmailDomainHealthService $health): int
    {
        $paused = $health->checkAll();
        if ($paused) {
            $this->warn("Paused {$paused} domain(s) because of high bounce/complaint rates.");
        }

        return self::SUCCESS;
    }
}
