<?php

namespace App\Http\Middleware;

use App\Services\PusherConfiguration;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApplyPlatformBroadcastSettings
{
    public function handle(Request $request, Closure $next): Response
    {
        $configuration = app(PusherConfiguration::class);
        $configuration->apply();

        if ($request->isMethod('POST')
            && $request->is('api/broadcasting/auth')
            && !$configuration->isEnabled()) {
            return response()->json([
                'message' => 'Realtime broadcasting is not configured.',
            ], 503);
        }

        return $next($request);
    }
}
