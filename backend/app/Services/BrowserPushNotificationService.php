<?php

namespace App\Services;

use App\Models\PushSubscription;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

class BrowserPushNotificationService
{
    public function sendToUsers(iterable $users, array $payload): void
    {
        $userIds = collect($users)
            ->map(fn ($user) => $user instanceof User ? $user->getKey() : $user)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (!$userIds) {
            return;
        }

        $this->sendToSubscriptions(
            PushSubscription::query()->whereIn('user_id', $userIds)->get(),
            $payload
        );
    }

    public function sendToNotificationRecipients(int $notificationId, array $payload): void
    {
        $recipientIds = DB::table('notification_details')
            ->where('notification_id', $notificationId)
            ->select('user_id');

        $this->sendToSubscriptions(
            PushSubscription::query()->whereIn('user_id', $recipientIds)->get(),
            $payload
        );
    }

    private function sendToSubscriptions(iterable $subscriptions, array $payload): void
    {
        $subscriptions = collect($subscriptions);
        if ($subscriptions->isEmpty()) {
            return;
        }

        $vapid = config('push.vapid');
        if (!filled($vapid['public_key'] ?? null)
            || !filled($vapid['private_key'] ?? null)
            || !filled($vapid['subject'] ?? null)) {
            Log::warning('Browser push delivery skipped because VAPID configuration is incomplete.', [
                'subscription_count' => $subscriptions->count(),
            ]);
            return;
        }

        try {
            $webPush = new WebPush([
                'VAPID' => [
                    'subject' => $vapid['subject'],
                    'publicKey' => $vapid['public_key'],
                    'privateKey' => $vapid['private_key'],
                ],
            ], ['TTL' => 60, 'urgency' => 'normal']);

            $message = json_encode([
                'title' => $this->limitText((string) ($payload['title'] ?? 'Canteen update'), 120),
                'body' => $this->limitText((string) ($payload['body'] ?? ''), 240),
                'url' => $this->safePath($payload['url'] ?? '/'),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            foreach ($subscriptions as $subscription) {
                try {
                    $webPush->queueNotification(
                        Subscription::create([
                            'endpoint' => $subscription->endpoint,
                            'publicKey' => $subscription->public_key,
                            'authToken' => $subscription->auth_token,
                            'contentEncoding' => $subscription->content_encoding,
                        ]),
                        $message
                    );
                } catch (Throwable $error) {
                    Log::error('Unable to queue a browser push notification.', [
                        'subscription_hash' => $subscription->endpoint_hash,
                        'error_class' => $error::class,
                    ]);
                }
            }

            foreach ($webPush->flush() as $report) {
                $endpointHash = hash('sha256', $report->getEndpoint());
                if ($report->isSuccess()) {
                    continue;
                }

                if ($report->isSubscriptionExpired()) {
                    PushSubscription::query()->where('endpoint_hash', $endpointHash)->delete();
                    continue;
                }

                Log::warning('Browser push delivery failed.', [
                    'subscription_hash' => $endpointHash,
                    'reason' => $report->getReason(),
                ]);
            }
        } catch (Throwable $error) {
            Log::error('Browser push delivery could not be completed.', [
                'subscription_count' => $subscriptions->count(),
                'error_class' => $error::class,
            ]);
        }
    }

    private function limitText(string $value, int $limit): string
    {
        $text = trim(strip_tags($value));

        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit - 1).'…' : $text;
    }

    private function safePath(mixed $url): string
    {
        if (!is_string($url) || $url === '' || !str_starts_with($url, '/')
            || str_starts_with($url, '//') || str_contains($url, '\\')) {
            $url = '/';
        }

        $isPlatformPath = $url === '/platform' || str_starts_with($url, '/platform/');
        if (!$isPlatformPath && !str_starts_with($url, '/t/')) {
            $tenant = app(TenantContext::class)->tenant();
            if ($tenant) {
                return '/t/'.rawurlencode($tenant->slug).$url;
            }
        }

        return $url;
    }
}
