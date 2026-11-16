<?php

namespace App\Providers;

use App\Models\CSVData;
use App\Observers\CSVDataSearchObserver;
use App\Services\Email\EmailTransport;
use App\Services\Email\SesEmailTransport;
use Aws\SesV2\SesV2Client;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->app->singleton(SesV2Client::class, function () {
            $ses = config('services.ses');

            return new SesV2Client([
                'version' => '2019-09-27',
                'region' => $ses['region'] ?: 'eu-north-1',
                'credentials' => ['key' => (string) $ses['key'], 'secret' => (string) $ses['secret']],
                'http' => ['connect_timeout' => 5, 'timeout' => 15],
            ]);
        });
        $this->app->bind(EmailTransport::class, SesEmailTransport::class);
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // Replace Scout's synchronous observer with a resilient observer so a
        // Typesense outage cannot block writes to the primary MariaDB database.
        CSVData::disableSearchSyncing();
        CSVData::observe(CSVDataSearchObserver::class);
    }
}
