<?php

namespace App\Providers;

use App\Tenancy\TenantContext;
use App\Services\PusherConfiguration;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
        $this->app->singleton(PusherConfiguration::class);
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot(): void
    {
        //
    }
}
