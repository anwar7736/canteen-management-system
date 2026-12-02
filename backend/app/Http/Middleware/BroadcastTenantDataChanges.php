<?php

namespace App\Http\Middleware;

use App\Events\TenantDataChanged;
use App\Services\RealtimeEventPublisher;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class BroadcastTenantDataChanges
{
    public function __construct(
        private TenantContext $tenantContext,
        private RealtimeEventPublisher $eventPublisher
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $tenant = $this->tenantContext->tenant();

        if (
            $tenant !== null
            && $response->getStatusCode() < 400
            && $this->isDataMutation($request)
        ) {
            $this->eventPublisher->publish(new TenantDataChanged($tenant->slug));
        }

        return $response;
    }

    private function isDataMutation(Request $request): bool
    {
        if (
            !$request->is('api/*')
            || preg_match('~^api/(?:login|logout|email_verification|otp_verification|forget_password|reset_password|broadcasting|push|support)(?:/|$)~i', $request->path()) === 1
            || preg_match('~^api/(?:Get[A-Z]|(?:user|tenant)/assistant/(?:message|report|payment-diagnose)(?:/|$))~i', $request->path()) === 1
        ) {
            return false;
        }

        if (in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return true;
        }

        return $request->isMethod('GET')
            && preg_match('~(?:^|/)(?:Delete|Restore|SetReadStatus|SetUnreadStatus)[A-Za-z0-9_-]*(?:/|$)~i', $request->path()) === 1;
    }
}
