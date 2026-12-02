<?php

namespace App\Providers;

use App\Http\Middleware\ApplyPlatformBroadcastSettings;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\ServiceProvider;

class BroadcastServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot(): void
    {
        Broadcast::routes([
            'prefix' => 'api',
            'middleware' => ['api', 'auth:sanctum', ApplyPlatformBroadcastSettings::class],
        ]);

        require base_path('routes/channels.php');
    }
}
