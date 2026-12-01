<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PushSubscriptionController extends Controller
{
    public function vapidPublicKey()
    {
        abort_unless($this->isConfigured(), 503, 'Browser push notifications are not configured.');

        return response()->json(['publicKey' => config('push.vapid.public_key')]);
    }

    public function status(Request $request)
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'max:4096'],
        ]);
        $query = $this->subscriptionsFor($request->user());

        return response()->json([
            'enabled' => $query->where('endpoint_hash', hash('sha256', $validated['endpoint']))->exists(),
        ]);
    }

    public function subscribe(Request $request)
    {
        abort_unless($this->isConfigured(), 503, 'Browser push notifications are not configured.');

        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'max:4096', 'url:https'],
            'keys.p256dh' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{80,90}$/'],
            'keys.auth' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{20,24}$/'],
            'contentEncoding' => ['nullable', 'string', 'in:aes128gcm,aesgcm'],
        ]);

        $host = strtolower((string) parse_url($validated['endpoint'], PHP_URL_HOST));
        $port = parse_url($validated['endpoint'], PHP_URL_PORT);
        $allowedHosts = config('push.allowed_endpoint_hosts', []);
        $isAllowedHost = collect($allowedHosts)->contains(
            fn (string $allowedHost) => $host === $allowedHost || Str::endsWith($host, '.'.$allowedHost)
        );
        if (!$isAllowedHost || ($port !== null && $port !== 443)
            || parse_url($validated['endpoint'], PHP_URL_USER) !== null
            || parse_url($validated['endpoint'], PHP_URL_PASS) !== null) {
            throw ValidationException::withMessages([
                'endpoint' => 'The browser push service endpoint is not supported.',
            ]);
        }

        $user = $request->user();
        $tenantId = $user->role === 'platform_admin' ? null : $this->tenantIdFor($user);

        PushSubscription::updateOrCreate(
            [
                'user_id' => $user->getKey(),
                'endpoint_hash' => hash('sha256', $validated['endpoint']),
            ],
            [
                'tenant_id' => $tenantId,
                'user_id' => $user->getKey(),
                'endpoint' => $validated['endpoint'],
                'public_key' => $validated['keys']['p256dh'],
                'auth_token' => $validated['keys']['auth'],
                'content_encoding' => $validated['contentEncoding'] ?? 'aes128gcm',
                'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            ]
        );

        return response()->json(['enabled' => true], 201);
    }

    public function unsubscribe(Request $request)
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'max:4096'],
        ]);
        $query = $this->subscriptionsFor($request->user());
        $query->where('endpoint_hash', hash('sha256', $validated['endpoint']))->delete();

        return response()->json(['enabled' => false]);
    }

    private function subscriptionsFor(User $user)
    {
        $query = PushSubscription::query()->where('user_id', $user->getKey());

        if ($user->role === 'platform_admin') {
            return $query->whereNull('tenant_id');
        }

        return $query->where('tenant_id', $this->tenantIdFor($user));
    }

    private function tenantIdFor(User $user): ?int
    {
        if ($user->role === 'platform_admin') {
            return null;
        }

        $tenantId = app(TenantContext::class)->id();
        abort_unless($tenantId !== null && (int) $user->tenant_id === $tenantId, 403);

        return $tenantId;
    }

    private function isConfigured(): bool
    {
        return filled(config('push.vapid.public_key'))
            && filled(config('push.vapid.private_key'))
            && filled(config('push.vapid.subject'));
    }
}
