<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('whatsapp:dispatch-scheduled-campaigns')
            ->everyMinute()
            ->withoutOverlapping();

        $schedule->command('email:dispatch-scheduled-campaigns')
            ->everyMinute()
            ->withoutOverlapping();

        $schedule->command('email:check-domain-health')
            ->hourly()
            ->withoutOverlapping();

        $schedule->command('email:purge-transactional-attachments')
            ->dailyAt('03:10')
            ->withoutOverlapping();

        $schedule->command('contact-media:purge-expired')
            ->dailyAt('02:30')
            ->withoutOverlapping();

        $schedule->command('sticky-notes:archive-expired')
            ->everyMinute()
            ->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
