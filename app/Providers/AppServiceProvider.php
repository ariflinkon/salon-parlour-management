<?php

namespace App\Providers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Carbon::setLocale('bn');
        // Links are made from the address in .env, also behind a proxy and in a folder such as /salon.
        URL::forceRootUrl(rtrim((string) config('app.url'), '/'));
        str_starts_with((string) config('app.url'), 'https://') && URL::forceScheme('https');
        Model::preventLazyLoading($this->app->runningUnitTests());
    }
}
