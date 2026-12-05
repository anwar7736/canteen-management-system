<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_admin_notification_endpoints_only_allow_the_sending_admin_in_its_tenant(): void
    {
        [$tenant, $otherTenant] = $this->createTenants();
        $this->subscribeTenants([$tenant, $otherTenant]);
        $owner = $this->createUser($tenant, 'admin', 'sender-admin');
        $sameTenantAdmin = $this->createUser($tenant, 'admin', 'other-admin');
        $otherTenantAdmin = $this->createUser($otherTenant, 'admin', 'foreign-admin');
        $ownNoticeId = $this->createNotification($tenant, $owner, 'Owner notice');
        $sameTenantNoticeId = $this->createNotification($tenant, $owner, 'Same tenant notice');
        $otherTenantNoticeId = $this->createNotification($otherTenant, $otherTenantAdmin, 'Other tenant notice');

        Sanctum::actingAs($sameTenantAdmin, ['admin']);
        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->getJson("/api/GetNotification/{$sameTenantNoticeId}")
            ->assertNotFound();
        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->postJson('/api/EditNotification', [
                'notify_id' => $sameTenantNoticeId,
                'msg_title' => 'Changed by another admin',
                'msg_body' => '<p>Not allowed</p>',
            ])
            ->assertNotFound();
        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->deleteJson("/api/DeleteNotification/{$sameTenantNoticeId}")
            ->assertNotFound();

        Sanctum::actingAs($otherTenantAdmin, ['admin']);
        $this->withHeader('X-Tenant-Slug', $otherTenant->slug)
            ->getJson("/api/GetNotification/{$ownNoticeId}")
            ->assertNotFound();
        $this->withHeader('X-Tenant-Slug', $otherTenant->slug)
            ->postJson('/api/EditNotification', [
                'notify_id' => $ownNoticeId,
                'msg_title' => 'Changed across tenants',
                'msg_body' => '<p>Not allowed</p>',
            ])
            ->assertNotFound();
        $this->withHeader('X-Tenant-Slug', $otherTenant->slug)
            ->deleteJson("/api/DeleteNotification/{$ownNoticeId}")
            ->assertNotFound();

        $this->assertSame('Same tenant notice', DB::table('notifications')->where('id', $sameTenantNoticeId)->value('msg_title'));
        $this->assertSame('Owner notice', DB::table('notifications')->where('id', $ownNoticeId)->value('msg_title'));
        $this->assertDatabaseHas('notifications', ['id' => $otherTenantNoticeId]);

        Sanctum::actingAs($owner, ['admin']);
        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->getJson("/api/GetNotification/{$ownNoticeId}")
            ->assertOk()
            ->assertJsonPath('0.msg_title', 'Owner notice');
        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->postJson('/api/EditNotification', [
                'notify_id' => $ownNoticeId,
                'msg_title' => 'Updated by sender',
                'msg_body' => '<p>Valid body</p>',
            ])
            ->assertOk()
            ->assertSee('1');
        $this->assertSame('Updated by sender', DB::table('notifications')->where('id', $ownNoticeId)->value('msg_title'));
        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->deleteJson("/api/DeleteNotification/{$ownNoticeId}")
            ->assertOk()
            ->assertSee('1');
        $this->assertDatabaseMissing('notifications', ['id' => $ownNoticeId]);
    }

    public function test_member_can_only_edit_or_delete_own_messages_in_its_tenant(): void
    {
        [$tenant, $otherTenant] = $this->createTenants();
        $tenantAdmin = $this->createUser($tenant, 'admin', 'message-admin');
        $otherTenantAdmin = $this->createUser($otherTenant, 'admin', 'foreign-message-admin');
        $sender = $this->createUser($tenant, 'user', 'message-sender');
        $sameTenantMember = $this->createUser($tenant, 'user', 'other-message-sender');
        $foreignTenantMember = $this->createUser($otherTenant, 'user', 'foreign-message-sender');
        $senderNoticeId = $this->createNotification($tenant, $sender, 'Sender message', $tenantAdmin);
        $foreignNoticeId = $this->createNotification($otherTenant, $foreignTenantMember, 'Foreign message', $otherTenantAdmin);

        Sanctum::actingAs($sender, ['user']);
        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->getJson("/api/GetSelfCreatedNotification/{$sender->id}")
            ->assertOk()
            ->assertJsonPath('0.notification_id', $senderNoticeId);
        DB::table('notification_details')->where('notification_id', $senderNoticeId)->delete();
        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->getJson("/api/GetSelfCreatedNotification/{$sender->id}")
            ->assertOk()
            ->assertJsonPath('0.notification_id', $senderNoticeId);

        Sanctum::actingAs($sameTenantMember, ['user']);
        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->patchJson("/api/user/notifications/{$senderNoticeId}", [
                'msg_title' => 'Unauthorized update',
                'msg_body' => '<p>Not allowed</p>',
            ])
            ->assertNotFound();
        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->deleteJson("/api/user/notifications/{$senderNoticeId}")
            ->assertNotFound();

        Sanctum::actingAs($foreignTenantMember, ['user']);
        $this->withHeader('X-Tenant-Slug', $otherTenant->slug)
            ->patchJson("/api/user/notifications/{$senderNoticeId}", [
                'msg_title' => 'Cross-tenant update',
                'msg_body' => '<p>Not allowed</p>',
            ])
            ->assertNotFound();

        Sanctum::actingAs($sender, ['user']);
        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->patchJson("/api/user/notifications/{$senderNoticeId}", [
                'msg_title' => 'Updated by member',
                'msg_body' => '<p>Updated content</p>',
            ])
            ->assertOk()
            ->assertSee('1');
        $this->assertSame('Updated by member', DB::table('notifications')->where('id', $senderNoticeId)->value('msg_title'));

        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->patchJson("/api/user/notifications/{$senderNoticeId}", [
                'msg_title' => 'Empty body',
                'msg_body' => '<p><br></p>',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('msg_body');

        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->deleteJson("/api/user/notifications/{$senderNoticeId}")
            ->assertOk()
            ->assertSee('1');
        $this->assertDatabaseMissing('notifications', ['id' => $senderNoticeId]);
        $this->assertDatabaseHas('notifications', ['id' => $foreignNoticeId]);
    }

    public function test_platform_notice_history_edits_and_deletes_a_broadcast_as_one_owned_group(): void
    {
        [$tenant, $otherTenant] = $this->createTenants();
        $firstAdmin = $this->createUser($tenant, 'admin', 'platform-broadcast-first-admin');
        $secondAdmin = $this->createUser($otherTenant, 'admin', 'platform-broadcast-second-admin');
        app(TenantContext::class)->setPlatformContext();
        $platformAdmin = $this->createUser(null, 'platform_admin', 'broadcast-platform-owner');
        $otherPlatformAdmin = $this->createUser(null, 'platform_admin', 'broadcast-platform-other');
        Sanctum::actingAs($platformAdmin, ['platform_admin']);

        $this->postJson('/api/platform/assistant/notices/drafts', [
            'action' => 'send_selected_tenant_admin_notice',
            'title' => 'Platform update',
            'body' => '<p><br></p>',
            'tenant_ids' => [$tenant->id, $otherTenant->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('body');

        $draft = $this->postJson('/api/platform/assistant/notices/drafts', [
            'action' => 'send_selected_tenant_admin_notice',
            'title' => 'Platform update',
            'body' => '<p>Initial broadcast</p>',
            'tenant_ids' => [$tenant->id, $otherTenant->id],
        ])->assertCreated();
        $draftId = $draft->json('draft_id');
        $this->postJson("/api/platform/assistant/notices/drafts/{$draftId}/confirm")
            ->assertOk()
            ->assertJsonPath('tenant_count', 2)
            ->assertJsonPath('recipient_count', 2);

        $group = DB::table('platform_notice_groups')->sole();
        $notifications = DB::table('notifications')->where('platform_notice_group_id', $group->id)->orderBy('tenant_id')->get();
        $this->assertCount(2, $notifications);
        $this->assertSame($platformAdmin->id, (int) $group->platform_admin_id);
        $this->assertSame([$tenant->id, $otherTenant->id], $notifications->pluck('tenant_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([$platformAdmin->id, $platformAdmin->id], $notifications->pluck('author_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(2, (int) $group->tenant_count);
        $this->assertSame(2, (int) $group->recipient_count);

        $this->getJson('/api/platform/notifications/sent')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.group_id', $group->id);

        Sanctum::actingAs($otherPlatformAdmin, ['platform_admin']);
        $this->patchJson("/api/platform/notifications/sent/{$group->id}", [
            'msg_title' => 'Unauthorized change',
            'msg_body' => '<p>Not allowed</p>',
        ])->assertNotFound();
        $this->deleteJson("/api/platform/notifications/sent/{$group->id}")->assertNotFound();
        $this->assertSame('Platform update', DB::table('notifications')->where('platform_notice_group_id', $group->id)->value('msg_title'));

        Sanctum::actingAs($platformAdmin, ['platform_admin']);
        $this->patchJson("/api/platform/notifications/sent/{$group->id}", [
            'msg_title' => 'Updated broadcast',
            'msg_body' => '<p>Changed for every tenant</p>',
        ])->assertOk()->assertJsonPath('updated', true);
        $this->assertSame(
            ['Updated broadcast', 'Updated broadcast'],
            DB::table('notifications')->where('platform_notice_group_id', $group->id)->orderBy('tenant_id')->pluck('msg_title')->all()
        );
        $this->assertSame(
            ['<p>Changed for every tenant</p>', '<p>Changed for every tenant</p>'],
            DB::table('notifications')->where('platform_notice_group_id', $group->id)->orderBy('tenant_id')->pluck('msg_body')->all()
        );

        $this->deleteJson("/api/platform/notifications/sent/{$group->id}")
            ->assertOk()
            ->assertJsonPath('deleted', true);
        $this->assertDatabaseMissing('platform_notice_groups', ['id' => $group->id]);
        $this->assertDatabaseMissing('notifications', ['platform_notice_group_id' => $group->id]);
        $this->assertSame(0, DB::table('notification_details')->whereIn('user_id', [$firstAdmin->id, $secondAdmin->id])->count());
    }

    private function createTenants(): array
    {
        $name = $this->uniqueSuffix();
        return [
            Tenant::create(['name' => 'Notice Tenant '.$name, 'slug' => 'notice-tenant-'.$name, 'status' => 'active']),
            Tenant::create(['name' => 'Other Notice Tenant '.$name, 'slug' => 'other-notice-tenant-'.$name, 'status' => 'active']),
        ];
    }

    private function subscribeTenants(array $tenants): void
    {
        $plan = SubscriptionPlan::create([
            'name' => 'Notification test plan '.$this->uniqueSuffix(),
            'slug' => 'notification-test-plan-'.$this->uniqueSuffix(),
            'price' => 100,
            'currency' => 'BDT',
            'interval' => 'monthly',
            'trial_days' => 0,
            'active' => true,
        ]);
        foreach ($tenants as $tenant) {
            TenantSubscription::create([
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'status' => 'active',
            ]);
        }
    }

    private function createUser(?Tenant $tenant, string $role, string $suffix): User
    {
        return User::create([
            'tenant_id' => $tenant?->id,
            'name' => ucfirst($suffix),
            'username' => $suffix,
            'email' => $suffix.'@example.test',
            'phone' => random_int(1000000000, 9999999999),
            'token_no' => random_int(111111, 999999),
            'role' => $role,
            'status' => 'active',
            'password' => Hash::make('notification-test-password'),
        ]);
    }

    private function createNotification(Tenant $tenant, User $author, string $title, ?User $recipient = null): int
    {
        $createdAt = now('Asia/Dhaka');
        $notificationId = DB::table('notifications')->insertGetId([
            'tenant_id' => $tenant->id,
            'author_id' => $author->id,
            'author_name' => $author->name,
            'msg_title' => $title,
            'msg_body' => '<p>Notice body</p>',
            'create_date' => $createdAt->toDateString(),
            'create_time' => $createdAt->format('H:i:s'),
        ]);

        if ($recipient) {
            DB::table('notification_details')->insert([
                'tenant_id' => $tenant->id,
                'notification_id' => $notificationId,
                'user_id' => $recipient->id,
                'status' => 'Latest',
                'create_date' => $createdAt->toDateString(),
                'create_time' => $createdAt->format('H:i:s'),
            ]);
        }

        return $notificationId;
    }

    private function uniqueSuffix(): string
    {
        return strtolower(str_replace('.', '', uniqid('notice', true)));
    }
}
