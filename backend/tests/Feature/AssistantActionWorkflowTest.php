<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssistantActionWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Tenant $otherTenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant('assistant-action-tenant');
        $this->otherTenant = $this->createTenant('assistant-action-other');
        app(TenantContext::class)->set($this->tenant);
        $plan = SubscriptionPlan::create([
            'name' => 'Assistant Action Plan',
            'slug' => 'assistant-action-plan',
            'price' => 100,
            'currency' => 'BDT',
            'interval' => 'monthly',
            'trial_days' => 0,
            'active' => true,
        ]);
        TenantSubscription::create([
            'tenant_id' => $this->tenant->id,
            'plan_id' => $plan->id,
            'status' => 'active',
        ]);
    }

    public function test_tenant_announcement_needs_a_preview_confirmation_and_is_audited(): void
    {
        $admin = $this->createUser($this->tenant, 'admin', 'announcement-admin');
        $activeMember = $this->createUser($this->tenant, 'user', 'announcement-active-member');
        $this->createUser($this->tenant, 'user', 'announcement-inactive-member', 'inactive');
        Sanctum::actingAs($admin, ['admin']);
        $this->configureWebhook();
        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'action_draft',
                'message' => 'Review the announcement before sending it.',
                'order_draft' => null,
                'report_draft' => null,
                'action_draft' => [
                    'action' => 'send_all_members_announcement',
                    'title' => 'Menu update',
                    'body' => 'The menu is updated for tomorrow.',
                ],
            ]),
        ]);
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];

        $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/message', [
                'messages' => [['role' => 'user', 'content' => 'Tell members the menu is updated for tomorrow.']],
            ])
            ->assertOk()
            ->assertJsonPath('type', 'action_draft')
            ->assertJsonPath('action_draft.action', 'send_all_members_announcement');

        Http::assertSent(function (ClientRequest $request) {
            $payload = $request->data();

            return $payload['context']['panel'] === 'tenant_admin'
                && !array_key_exists('tenant_id', $payload)
                && !array_key_exists('user_id', $payload);
        });

        $draftResponse = $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/announcements/drafts', [
                'action' => 'send_all_members_announcement',
                'title' => 'Menu update',
                'body' => 'The menu is updated for tomorrow.',
            ])
            ->assertCreated()
            ->assertJsonPath('recipient_count', 1);
        $draftId = $draftResponse->json('draft_id');
        $this->assertSame(0, DB::table('notifications')->count());

        $this->withHeaders($headers)
            ->postJson("/api/tenant/assistant/announcements/drafts/{$draftId}/confirm")
            ->assertOk()
            ->assertJsonPath('recipient_count', 1);

        $notification = DB::table('notifications')->sole();
        $this->assertSame($this->tenant->id, (int) $notification->tenant_id);
        $this->assertSame($admin->id, (int) $notification->author_id);
        $this->assertSame('Menu update', $notification->msg_title);
        $this->assertSame(
            [$activeMember->id],
            DB::table('notification_details')->pluck('user_id')->map(fn ($id) => (int) $id)->all()
        );
        $this->assertDatabaseHas('assistant_action_audits', [
            'id' => $draftId,
            'actor_id' => $admin->id,
            'actor_role' => 'admin',
            'tenant_id' => $this->tenant->id,
            'status' => 'confirmed',
            'recipient_count' => 1,
        ]);
        $auditPayload = json_decode(
            DB::table('assistant_action_audits')->where('id', $draftId)->value('payload'),
            true
        );
        $this->assertSame(
            hash('sha256', "Menu update\nThe menu is updated for tomorrow."),
            $auditPayload['content_sha256']
        );
        $this->assertArrayNotHasKey('body', $auditPayload);

        $this->withHeaders($headers)
            ->postJson("/api/tenant/assistant/announcements/drafts/{$draftId}/confirm")
            ->assertStatus(409);
        $this->assertSame(1, DB::table('notifications')->count());
    }

    public function test_platform_notice_targets_only_selected_active_tenant_admins_and_is_audited(): void
    {
        $this->createUser($this->tenant, 'admin', 'selected-tenant-admin');
        $this->createUser($this->otherTenant, 'admin', 'other-selected-tenant-admin');
        $this->createUser($this->otherTenant, 'admin', 'inactive-selected-tenant-admin', 'inactive');
        $this->createUser($this->otherTenant, 'user', 'other-tenant-member');
        app(TenantContext::class)->setPlatformContext();
        $platformAdmin = $this->createUser(null, 'platform_admin', 'assistant-platform-admin');
        Sanctum::actingAs($platformAdmin, ['platform_admin']);
        $this->configureWebhook();
        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'action_draft',
                'message' => 'Select tenant admins, then review the notice.',
                'order_draft' => null,
                'report_draft' => null,
                'action_draft' => [
                    'action' => 'send_selected_tenant_admin_notice',
                    'title' => 'Service update',
                    'body' => 'The platform will be updated tonight.',
                ],
            ]),
        ]);

        $this->postJson('/api/platform/assistant/message', [
            'messages' => [['role' => 'user', 'content' => 'Tell selected admins about tonight’s update.']],
        ])
            ->assertOk()
            ->assertJsonPath('type', 'action_draft')
            ->assertJsonPath('action_draft.action', 'send_selected_tenant_admin_notice');

        Http::assertSent(function (ClientRequest $request) {
            $payload = $request->data();

            return $payload['context']['panel'] === 'platform_admin'
                && !array_key_exists('tenant_id', $payload)
                && !array_key_exists('user_id', $payload);
        });

        $this->getJson('/api/platform/assistant/notice-tenants?q=assistant-action')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.active_admin_count', 1);

        $draftResponse = $this->postJson('/api/platform/assistant/notices/drafts', [
            'action' => 'send_selected_tenant_admin_notice',
            'title' => 'Service update',
            'body' => 'The platform will be updated tonight.',
            'tenant_ids' => [$this->tenant->id, $this->otherTenant->id],
        ])
            ->assertCreated()
            ->assertJsonPath('tenant_count', 2)
            ->assertJsonPath('recipient_count', 2);
        $draftId = $draftResponse->json('draft_id');
        $this->assertSame(0, DB::table('notifications')->count());

        $this->postJson("/api/platform/assistant/notices/drafts/{$draftId}/confirm")
            ->assertOk()
            ->assertJsonPath('tenant_count', 2)
            ->assertJsonPath('recipient_count', 2);

        $notifications = DB::table('notifications')->orderBy('tenant_id')->get();
        $this->assertCount(2, $notifications);
        $this->assertSame(
            [$this->tenant->id, $this->otherTenant->id],
            $notifications->pluck('tenant_id')->map(fn ($id) => (int) $id)->all()
        );
        $this->assertSame(
            [$this->tenant->id, $this->otherTenant->id],
            DB::table('notification_details')->orderBy('tenant_id')->pluck('tenant_id')->map(fn ($id) => (int) $id)->all()
        );
        $this->assertDatabaseHas('assistant_action_audits', [
            'id' => $draftId,
            'actor_id' => $platformAdmin->id,
            'actor_role' => 'platform_admin',
            'tenant_id' => null,
            'status' => 'confirmed',
            'recipient_count' => 2,
            'tenant_count' => 2,
        ]);
        $platformAuditPayload = json_decode(
            DB::table('assistant_action_audits')->where('id', $draftId)->value('payload'),
            true
        );
        $this->assertSame(
            hash('sha256', "Service update\nThe platform will be updated tonight."),
            $platformAuditPayload['content_sha256']
        );
        $this->assertArrayNotHasKey('body', $platformAuditPayload);

        $this->postJson("/api/platform/assistant/notices/drafts/{$draftId}/confirm")
            ->assertStatus(409);
        $this->assertSame(2, DB::table('notifications')->count());

        $suspendedTenant = $this->createTenant('assistant-action-suspended');
        $this->createUser($suspendedTenant, 'admin', 'suspended-tenant-admin');
        $suspendedTenant->update(['status' => 'suspended']);

        $allTenantsDraft = $this->postJson('/api/platform/assistant/notices/drafts', [
            'action' => 'send_selected_tenant_admin_notice',
            'title' => 'All active workspaces',
            'body' => 'Platform-wide update.',
            'all_tenants' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('tenant_count', 2)
            ->assertJsonPath('recipient_count', 2);
        $allTenantsDraftId = $allTenantsDraft->json('draft_id');

        $this->postJson("/api/platform/assistant/notices/drafts/{$allTenantsDraftId}/confirm")
            ->assertOk()
            ->assertJsonPath('tenant_count', 2)
            ->assertJsonPath('recipient_count', 2);
        $this->assertDatabaseMissing('notifications', ['tenant_id' => $suspendedTenant->id]);
        $this->assertDatabaseHas('assistant_action_audits', [
            'id' => $allTenantsDraftId,
            'status' => 'confirmed',
            'recipient_count' => 2,
            'tenant_count' => 2,
        ]);
    }

    public function test_platform_admin_can_suspend_and_reactivate_a_tenant_with_confirmation(): void
    {
        $tenantAdmin = $this->createUser($this->tenant, 'admin', 'tenant-status-admin');
        app(TenantContext::class)->setPlatformContext();
        $platformAdmin = $this->createUser(null, 'platform_admin', 'tenant-status-platform-admin');
        Sanctum::actingAs($platformAdmin, ['platform_admin']);
        $this->configureWebhook();
        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'action_draft',
                'message' => 'Choose a tenant and review the requested status change.',
                'order_draft' => null,
                'report_draft' => null,
                'action_draft' => [
                    'action' => 'set_tenant_status',
                    'status' => 'suspended',
                ],
            ]),
        ]);

        $this->postJson('/api/platform/assistant/message', [
            'messages' => [['role' => 'user', 'content' => 'Suspend the tenant.']],
        ])
            ->assertOk()
            ->assertJsonPath('action_draft.action', 'set_tenant_status')
            ->assertJsonPath('action_draft.status', 'suspended');
        Http::assertSent(function (ClientRequest $request) {
            $payload = $request->data();

            return $payload['context']['panel'] === 'platform_admin'
                && !array_key_exists('tenant_id', $payload)
                && !array_key_exists('user_id', $payload);
        });

        $this->getJson('/api/platform/assistant/status-tenants?q='.$this->tenant->slug)
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->tenant->id)
            ->assertJsonPath('data.0.status', 'active');

        $suspendDraft = $this->postJson('/api/platform/assistant/tenant-status/drafts', [
            'action' => 'set_tenant_status',
            'tenant_id' => $this->tenant->id,
            'status' => 'suspended',
        ])
            ->assertCreated()
            ->assertJsonPath('tenant.id', $this->tenant->id)
            ->assertJsonPath('previous_status', 'active')
            ->assertJsonPath('next_status', 'suspended');
        $suspendDraftId = $suspendDraft->json('draft_id');
        $this->assertDatabaseHas('tenants', ['id' => $this->tenant->id, 'status' => 'active']);

        $this->postJson("/api/platform/assistant/tenant-status/drafts/{$suspendDraftId}/confirm")
            ->assertOk()
            ->assertJsonPath('message', 'Tenant suspended.');
        $this->assertDatabaseHas('tenants', ['id' => $this->tenant->id, 'status' => 'suspended']);
        $this->assertDatabaseHas('assistant_action_audits', [
            'id' => $suspendDraftId,
            'actor_id' => $platformAdmin->id,
            'actor_role' => 'platform_admin',
            'tenant_id' => $this->tenant->id,
            'action' => 'set_tenant_status',
            'status' => 'confirmed',
        ]);
        $suspendAuditPayload = json_decode(
            DB::table('assistant_action_audits')->where('id', $suspendDraftId)->value('payload'),
            true
        );
        $this->assertArrayHasKey('change_sha256', $suspendAuditPayload);
        $this->assertSame(404, $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->getJson('/api/delivery/management')->status());

        $reactivateDraftId = $this->postJson('/api/platform/assistant/tenant-status/drafts', [
            'action' => 'set_tenant_status',
            'tenant_id' => $this->tenant->id,
            'status' => 'active',
        ])
            ->assertCreated()
            ->assertJsonPath('previous_status', 'suspended')
            ->assertJsonPath('next_status', 'active')
            ->json('draft_id');
        $this->postJson("/api/platform/assistant/tenant-status/drafts/{$reactivateDraftId}/confirm")
            ->assertOk()
            ->assertJsonPath('message', 'Tenant reactivated.');

        Sanctum::actingAs($tenantAdmin, ['admin']);
        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->getJson('/api/delivery/management')
            ->assertOk();
    }

    public function test_tenant_admin_can_send_a_confirmed_notice_to_active_platform_admins(): void
    {
        $admin = $this->createUser($this->tenant, 'admin', 'tenant-to-platform-admin');
        app(TenantContext::class)->setPlatformContext();
        $platformAdmin = $this->createUser(null, 'platform_admin', 'tenant-to-platform-recipient');
        $inactivePlatformAdmin = $this->createUser(null, 'platform_admin', 'tenant-to-platform-inactive', 'inactive');
        Sanctum::actingAs($admin, ['admin']);
        $this->configureWebhook();
        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'action_draft',
                'message' => 'Review the platform administrator notice before sending it.',
                'order_draft' => null,
                'report_draft' => null,
                'action_draft' => [
                    'action' => 'send_platform_admin_notice',
                    'title' => 'Tenant support request',
                    'body' => 'Please review this canteen request.',
                ],
            ]),
        ]);
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];

        $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/message', [
                'messages' => [['role' => 'user', 'content' => 'Send a request to the platform administrators.']],
            ])
            ->assertOk()
            ->assertJsonPath('action_draft.action', 'send_platform_admin_notice');

        Http::assertSent(function (ClientRequest $request) {
            $payload = $request->data();

            return $payload['context']['panel'] === 'tenant_admin'
                && !array_key_exists('tenant_id', $payload)
                && !array_key_exists('user_id', $payload);
        });

        $draftId = $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/platform-notices/drafts', [
                'action' => 'send_platform_admin_notice',
                'title' => 'Tenant support request',
                'body' => 'Please review this canteen request.',
            ])
            ->assertCreated()
            ->assertJsonPath('recipient_count', 1)
            ->json('draft_id');
        $this->assertSame(0, DB::table('notifications')->count());

        $this->withHeaders($headers)
            ->postJson("/api/tenant/assistant/platform-notices/drafts/{$draftId}/confirm")
            ->assertOk()
            ->assertJsonPath('recipient_count', 1);

        $notification = DB::table('notifications')->sole();
        $this->assertSame($this->tenant->id, (int) $notification->tenant_id);
        $this->assertSame($admin->id, (int) $notification->author_id);
        $this->assertDatabaseHas('notification_details', [
            'tenant_id' => $this->tenant->id,
            'notification_id' => $notification->id,
            'user_id' => $platformAdmin->id,
            'status' => 'Latest',
        ]);
        $this->assertDatabaseMissing('notification_details', [
            'notification_id' => $notification->id,
            'user_id' => User::where('username', 'tenant-to-platform-inactive')->value('id'),
        ]);
        $auditPayload = json_decode(
            DB::table('assistant_action_audits')->where('id', $draftId)->value('payload'),
            true
        );
        $this->assertSame(
            hash('sha256', "Tenant support request\nPlease review this canteen request."),
            $auditPayload['content_sha256']
        );
        $this->assertSame('active_platform_admins', $auditPayload['recipient_scope']);

        app(TenantContext::class)->setPlatformContext();
        Sanctum::actingAs($platformAdmin, ['platform_admin']);
        $this->getJson('/api/platform/notifications')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.tenant_name', $this->tenant->name)
            ->assertJsonPath('data.0.msg_title', 'Tenant support request')
            ->assertJsonPath('data.0.status', 'Latest');
        $this->postJson("/api/platform/notifications/{$notification->id}/read")
            ->assertOk()
            ->assertJsonPath('status', 'Read');
        $this->getJson('/api/platform/notifications')
            ->assertJsonPath('data.0.status', 'Read');

        Sanctum::actingAs($inactivePlatformAdmin, ['platform_admin']);
        $this->getJson('/api/platform/notifications')
            ->assertOk()
            ->assertJsonPath('total', 0);
        $this->postJson("/api/platform/notifications/{$notification->id}/read")
            ->assertNotFound();
    }

    public function test_expired_announcement_draft_cannot_be_confirmed_and_drops_its_content(): void
    {
        $admin = $this->createUser($this->tenant, 'admin', 'expired-announcement-admin');
        $this->createUser($this->tenant, 'user', 'expired-announcement-member');
        Sanctum::actingAs($admin, ['admin']);
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];
        $draftId = $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/announcements/drafts', [
                'action' => 'send_all_members_announcement',
                'title' => 'Expiring notice',
                'body' => 'This message must never be delivered.',
            ])
            ->assertCreated()
            ->json('draft_id');
        DB::table('assistant_action_audits')
            ->where('id', $draftId)
            ->update(['expires_at' => now()->subMinute()]);

        $this->withHeaders($headers)
            ->postJson("/api/tenant/assistant/announcements/drafts/{$draftId}/confirm")
            ->assertStatus(410);

        $draft = DB::table('assistant_action_audits')->where('id', $draftId)->first();
        $this->assertSame('expired', $draft->status);
        $this->assertSame([], json_decode($draft->payload, true));
        $this->assertSame(0, DB::table('notifications')->count());
    }

    private function configureWebhook(): void
    {
        config([
            'services.n8n_assistant.webhook_url' => 'https://n8n.example/webhook/canteen-assistant',
            'services.n8n_assistant.webhook_token' => 'test-webhook-token',
        ]);
    }

    private function createTenant(string $slug): Tenant
    {
        return Tenant::create([
            'name' => ucfirst(str_replace('-', ' ', $slug)),
            'slug' => $slug,
            'status' => 'active',
        ]);
    }

    private function createUser(?Tenant $tenant, string $role, string $username, string $status = 'active'): User
    {
        return User::create([
            'tenant_id' => $tenant?->id,
            'name' => ucfirst($username),
            'username' => $username,
            'email' => $username.'@example.test',
            'phone' => '017'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'token_no' => random_int(111111, 999999),
            'role' => $role,
            'status' => $status,
            'password' => Hash::make('correct-password'),
        ]);
    }
}
