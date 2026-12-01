<?php

namespace App\Services;

use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TenantAdminPlatformNoticeDeliveryService
{
    public function send(User $author, string $title, string $body): int
    {
        $tenantId = app(TenantContext::class)->id();
        if ($tenantId === null || (int) $author->tenant_id !== $tenantId || $author->role !== 'admin') {
            throw new \LogicException('A tenant administrator context is required to send a platform notice.');
        }

        $recipients = User::withoutGlobalScope(TenantScope::class)
            ->whereNull('tenant_id')
            ->where('role', 'platform_admin')
            ->where('status', 'active')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
        if ($recipients->isEmpty()) {
            throw ValidationException::withMessages([
                'action' => ['There are no active platform administrators to receive this notice.'],
            ]);
        }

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

        DB::table('notification_details')->insert(
            $recipients->map(fn (User $recipient) => [
                'tenant_id' => $tenantId,
                'notification_id' => $notificationId,
                'user_id' => $recipient->getKey(),
                'status' => 'Latest',
                'create_date' => $createdAt->toDateString(),
                'create_time' => $createdAt->format('H:i:s'),
            ])->all()
        );

        DB::afterCommit(function () use ($notificationId, $title, $body) {
            app(BrowserPushNotificationService::class)->sendToNotificationRecipients(
                $notificationId,
                ['title' => $title, 'body' => $body, 'url' => '/platform/notifications']
            );
        });

        return $recipients->count();
    }
}
