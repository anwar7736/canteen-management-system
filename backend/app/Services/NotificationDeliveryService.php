<?php

namespace App\Services;

use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class NotificationDeliveryService
{
    public function send(
        User $author,
        iterable $recipients,
        string $title,
        string $body,
        string $url
    ): ?int {
        $tenantId = app(TenantContext::class)->id() ?? (int) $author->tenant_id;
        if ($tenantId <= 0) {
            throw new \LogicException('A tenant is required to store an in-app notification.');
        }

        return DB::transaction(function () use ($author, $recipients, $title, $body, $url, $tenantId) {
            $createdAt = now('Asia/Dhaka');
            $notificationId = DB::table('notifications')->insertGetId([
                'tenant_id' => $tenantId,
                'author_id' => $author->getKey(),
                'author_name' => $author->name,
                'msg_title' => mb_substr($title, 0, 255),
                'msg_body' => $body,
                'create_date' => $createdAt->toDateString(),
                'create_time' => $createdAt->format('H:i:s'),
            ]);

            $rows = [];
            $recipientCount = 0;
            foreach ($recipients as $recipient) {
                if (!$recipient instanceof User || (int) $recipient->tenant_id !== $tenantId) {
                    continue;
                }

                $rows[] = [
                    'tenant_id' => $tenantId,
                    'notification_id' => $notificationId,
                    'user_id' => $recipient->getKey(),
                    'status' => 'Latest',
                    'create_date' => $createdAt->toDateString(),
                    'create_time' => $createdAt->format('H:i:s'),
                ];
                $recipientCount++;

                if (count($rows) === 500) {
                    DB::table('notification_details')->insert($rows);
                    $rows = [];
                }
            }

            if ($rows) {
                DB::table('notification_details')->insert($rows);
            }

            if ($recipientCount === 0) {
                DB::table('notifications')->where('id', $notificationId)->delete();
                return null;
            }

            DB::afterCommit(function () use ($notificationId, $title, $body, $url) {
                app(BrowserPushNotificationService::class)->sendToNotificationRecipients(
                    $notificationId,
                    ['title' => $title, 'body' => $body, 'url' => $url]
                );
            });

            return $notificationId;
        });
    }
}
