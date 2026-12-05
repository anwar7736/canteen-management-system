<?php

namespace App\Services;

use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class PlatformNoticeDeliveryService
{
    public function send(User $author, array $tenantIds, string $title, string $body): array
    {
        $tenants = Tenant::query()
            ->whereIn('id', $tenantIds)
            ->where('status', 'active')
            ->orderBy('id')
            ->get(['id', 'name', 'slug']);
        if ($tenants->count() !== count($tenantIds)) {
            throw ValidationException::withMessages([
                'tenant_ids' => ['One or more selected workspaces are no longer active. Review the audience and try again.'],
            ]);
        }

        $adminsByTenant = User::withoutGlobalScope(TenantScope::class)
            ->whereIn('tenant_id', $tenantIds)
            ->where('role', 'admin')
            ->where('status', 'active')
            ->orderBy('id')
            ->get(['id', 'tenant_id'])
            ->groupBy('tenant_id');

        foreach ($tenants as $tenant) {
            if (($adminsByTenant->get($tenant->getKey()) ?? collect())->isEmpty()) {
                throw ValidationException::withMessages([
                    'tenant_ids' => ['A selected workspace no longer has an active administrator. Review the audience and try again.'],
                ]);
            }
        }

        $createdAt = now('Asia/Dhaka');
        $recipientCount = $adminsByTenant->sum(fn ($admins) => $admins->count());
        $groupId = (string) Str::uuid();
        DB::table('platform_notice_groups')->insert([
            'id' => $groupId,
            'platform_admin_id' => $author->getKey(),
            'title' => mb_substr($title, 0, 255),
            'body' => $body,
            'tenant_count' => $tenants->count(),
            'recipient_count' => $recipientCount,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        $notificationPushTargets = [];
        foreach ($tenants as $tenant) {
            $admins = $adminsByTenant->get($tenant->getKey());
            $notificationId = DB::table('notifications')->insertGetId([
                'tenant_id' => $tenant->getKey(),
                'platform_notice_group_id' => $groupId,
                'author_id' => $author->getKey(),
                'author_name' => $author->name,
                'msg_title' => mb_substr($title, 0, 255),
                'msg_body' => $body,
                'create_date' => $createdAt->toDateString(),
                'create_time' => $createdAt->format('H:i:s'),
            ]);
            $notificationPushTargets[] = [
                'notification_id' => $notificationId,
                'url' => '/t/'.rawurlencode($tenant->slug).'/admin/notification',
            ];

            foreach ($admins->chunk(500) as $adminChunk) {
                DB::table('notification_details')->insert(
                    $adminChunk->map(fn (User $admin) => [
                        'tenant_id' => $tenant->getKey(),
                        'notification_id' => $notificationId,
                        'user_id' => $admin->getKey(),
                        'status' => 'Latest',
                        'create_date' => $createdAt->toDateString(),
                        'create_time' => $createdAt->format('H:i:s'),
                    ])->all()
                );
            }
        }

        DB::afterCommit(function () use ($notificationPushTargets, $title, $body) {
            foreach ($notificationPushTargets as $target) {
                app(BrowserPushNotificationService::class)->sendToNotificationRecipients(
                    $target['notification_id'],
                    ['title' => $title, 'body' => $body, 'url' => $target['url']]
                );
            }
        });

        return [
            'tenant_count' => $tenants->count(),
            'recipient_count' => $recipientCount,
        ];
    }
}
