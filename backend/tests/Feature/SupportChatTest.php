<?php

namespace Tests\Feature;

use App\Events\SupportMessageSent;
use App\Events\SupportConversationRead;
use App\Events\SupportTypingStatus;
use App\Events\TenantDataChanged;
use Illuminate\Broadcasting\PrivateChannel;
use App\Models\AdminProfile;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\PusherConfiguration;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SupportChatTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Realtime Chat Canteen',
            'slug' => 'realtime-chat-canteen',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($this->tenant);
        $plan = SubscriptionPlan::create([
            'name' => 'Realtime Chat Plan',
            'slug' => 'realtime-chat-plan',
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

    public function test_member_and_tenant_admin_can_exchange_persisted_messages_and_private_channel_is_scoped(): void
    {
        Event::fake([SupportMessageSent::class]);
        app(PusherConfiguration::class)->save(
            '123456',
            'test-key',
            'test-secret',
            'mt1',
            false,
            false
        );
        $member = $this->createUser('user', 'chat-member');
        $otherMember = $this->createUser('user', 'chat-other-member');
        $otherTenant = Tenant::create([
            'name' => 'Another Chat Canteen',
            'slug' => 'another-chat-canteen',
            'status' => 'active',
        ]);
        $crossTenantMember = $this->createUser('user', 'chat-cross-tenant-member', $otherTenant);
        $admin = $this->createUser('admin', 'chat-admin');
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];
        Sanctum::actingAs($member, ['user']);

        $response = $this->withHeaders($headers)
            ->postJson('/api/user/support/conversations', [
                'subject' => 'Meal question',
                'body' => 'Is dinner available today?',
            ])
            ->assertCreated()
            ->assertJsonPath('conversation_type', 'member')
            ->assertJsonPath('messages.0.body', 'Is dinner available today?');
        $conversationId = $response->json('id');
        $this->withHeaders($headers)
            ->getJson('/api/user/support/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.latest_message.body', 'Is dinner available today?');

        $authResponse = $this->withHeaders($headers)
            ->postJson('/api/broadcasting/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => "private-support-conversations.{$conversationId}",
            ]);
        $authResponse->assertOk('Private channel authorization failed: '.$authResponse->getContent());
        $this->withHeaders($headers)
            ->postJson('/api/broadcasting/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => "private-user-support.{$member->id}",
            ])
            ->assertOk();

        Sanctum::actingAs($otherMember, ['user']);
        $this->withHeaders($headers)
            ->postJson('/api/broadcasting/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => "private-support-conversations.{$conversationId}",
            ])
            ->assertForbidden();
        $this->withHeaders($headers)
            ->postJson('/api/broadcasting/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => "private-user-support.{$member->id}",
            ])
            ->assertForbidden();
        $this->withHeaders($headers)
            ->getJson("/api/user/support/conversations/{$conversationId}")
            ->assertNotFound();

        Sanctum::actingAs($crossTenantMember, ['user']);
        $this->withHeaders($headers)
            ->postJson('/api/broadcasting/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => "private-support-conversations.{$conversationId}",
            ])
            ->assertForbidden();

        Sanctum::actingAs($admin, ['admin']);
        $this->withHeaders($headers)
            ->postJson('/api/broadcasting/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => "private-support-conversations.{$conversationId}",
            ])
            ->assertOk();
        $this->withHeaders($headers)
            ->getJson('/api/tenant/member-conversations')
            ->assertOk()
            ->assertJsonPath('data.0.id', $conversationId)
            ->assertJsonPath('data.0.creator.name', 'Chat member')
            ->assertJsonPath('data.0.latest_message.body', 'Is dinner available today?');
        $this->withHeaders($headers)
            ->getJson('/api/tenant/support/unread-count')
            ->assertOk()
            ->assertJsonPath('platform_support', 0)
            ->assertJsonPath('member_chats', 1);
        $this->withHeaders($headers)
            ->postJson("/api/tenant/member-conversations/{$conversationId}/messages", [
                'body' => 'Yes, dinner is available.',
            ])
            ->assertOk()
            ->assertJsonPath('messages.1.body', 'Yes, dinner is available.');
        $this->withHeaders($headers)
            ->getJson('/api/tenant/member-conversations')
            ->assertOk()
            ->assertJsonPath('data.0.latest_message.body', 'Yes, dinner is available.');

        Sanctum::actingAs($member, ['user']);
        $this->withHeaders($headers)
            ->getJson('/api/user/support/unread-count')
            ->assertOk()
            ->assertJsonPath('unread_count', 1);
        $this->withHeaders($headers)
            ->getJson("/api/user/support/conversations/{$conversationId}")
            ->assertOk()
            ->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.1.author_role', 'admin');

        Event::assertDispatched(SupportMessageSent::class, 2);
    }

    public function test_typing_status_is_authorized_and_broadcast_to_the_other_panel_inboxes(): void
    {
        Event::fake([SupportMessageSent::class, SupportTypingStatus::class]);
        app(PusherConfiguration::class)->save('123456', 'test-key', 'test-secret', 'mt1', false, false);

        $member = $this->createUser('user', 'typing-member');
        $admin = $this->createUser('admin', 'typing-admin');
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];
        Sanctum::actingAs($member, ['user']);

        $memberConversation = $this->withHeaders($headers)
            ->postJson('/api/user/support/conversations', [
                'subject' => 'Typing test',
                'body' => 'Initial member message.',
            ])
            ->assertCreated()
            ->json('id');

        $this->withHeaders($headers)
            ->postJson("/api/user/support/conversations/{$memberConversation}/typing", ['is_typing' => true])
            ->assertNoContent();

        $otherMember = $this->createUser('user', 'typing-other-member');
        Sanctum::actingAs($otherMember, ['user']);
        $this->withHeaders($headers)
            ->postJson("/api/user/support/conversations/{$memberConversation}/typing", ['is_typing' => true])
            ->assertNotFound();

        Sanctum::actingAs($admin, ['admin']);
        $this->withHeaders($headers)
            ->postJson("/api/tenant/member-conversations/{$memberConversation}/typing", ['is_typing' => true])
            ->assertNoContent();

        $platformConversation = $this->withHeaders($headers)
            ->postJson('/api/tenant/support/conversations', [
                'subject' => 'Platform support typing test',
                'body' => 'Initial tenant admin message.',
            ])
            ->assertCreated()
            ->json('id');

        $this->withHeaders($headers)
            ->postJson("/api/tenant/support/conversations/{$platformConversation}/typing", ['is_typing' => true])
            ->assertNoContent();

        $platformAdmin = User::create([
            'tenant_id' => null,
            'name' => 'Typing Platform Admin',
            'username' => 'typing-platform-admin',
            'email' => 'typing-platform-admin@example.test',
            'phone' => '1234567890',
            'token_no' => 999999,
            'role' => 'platform_admin',
            'status' => 'active',
            'password' => 'correct-password',
        ]);
        Sanctum::actingAs($platformAdmin, ['platform_admin']);
        $this->postJson("/api/platform/support/conversations/{$platformConversation}/typing", ['is_typing' => true])
            ->assertNoContent();

        Event::assertDispatched(SupportTypingStatus::class, 4);
        Event::assertDispatched(SupportTypingStatus::class, function (SupportTypingStatus $event) use ($memberConversation) {
            $channelNames = array_map(
                fn (PrivateChannel $channel) => $channel->name,
                $event->broadcastOn()
            );

            return $event->conversationId === $memberConversation
                && $event->authorRole === 'user'
                && in_array('private-tenant-support.'.$this->tenant->slug, $channelNames, true);
        });
        Event::assertDispatched(SupportTypingStatus::class, function (SupportTypingStatus $event) use ($platformConversation) {
            $channelNames = array_map(
                fn (PrivateChannel $channel) => $channel->name,
                $event->broadcastOn()
            );

            return $event->conversationId === $platformConversation
                && $event->authorRole === 'admin'
                && in_array('private-platform-support', $channelNames, true);
        });
        Event::assertDispatched(SupportTypingStatus::class, function (SupportTypingStatus $event) use ($platformConversation) {
            $channelNames = array_map(
                fn (PrivateChannel $channel) => $channel->name,
                $event->broadcastOn()
            );

            return $event->conversationId === $platformConversation
                && $event->authorRole === 'platform_admin'
                && in_array('private-tenant-support.'.$this->tenant->slug, $channelNames, true);
        });
    }

    public function test_conversation_unread_counts_are_per_user_and_opening_a_ticket_marks_it_read(): void
    {
        Event::fake([SupportMessageSent::class, SupportConversationRead::class, TenantDataChanged::class]);
        app(PusherConfiguration::class)->save('123456', 'test-key', 'test-secret', 'mt1', false, false);

        $member = $this->createUser('user', 'unread-member');
        $admin = $this->createUser('admin', 'unread-admin');
        $secondAdmin = $this->createUser('admin', 'unread-second-admin');
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];
        Sanctum::actingAs($member, ['user']);

        $memberConversationResponse = $this->withHeaders($headers)
            ->postJson('/api/user/support/conversations', [
                'subject' => 'Unread member test',
                'body' => 'First member message.',
            ])
            ->assertCreated()
            ->assertJsonPath('messages.0.is_read', false);
        $memberConversationId = $memberConversationResponse->json('id');
        $memberMessageId = $memberConversationResponse->json('messages.0.id');
        $this->withHeaders($headers)
            ->getJson('/api/user/support/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.unread_count', 0);

        Sanctum::actingAs($admin, ['admin']);
        $this->withHeaders($headers)
            ->getJson('/api/tenant/member-conversations')
            ->assertOk()
            ->assertJsonPath('data.0.unread_count', 1);
        $this->withHeaders($headers)
            ->postJson("/api/tenant/member-conversations/{$memberConversationId}/read")
            ->assertOk()
            ->assertJsonPath('unread_count', 0);
        $this->withHeaders($headers)
            ->getJson("/api/tenant/member-conversations/{$memberConversationId}")
            ->assertOk()
            ->assertJsonPath('messages.0.is_read', true);
        Event::assertDispatched(SupportConversationRead::class, function (SupportConversationRead $event) use ($memberConversationId, $memberMessageId, $admin) {
            $channels = array_map(fn (PrivateChannel $channel) => $channel->name, $event->broadcastOn());

            return $event->conversationId === $memberConversationId
                && $event->readerId === $admin->id
                && $event->lastReadMessageId === $memberMessageId
                && in_array('private-support-conversations.'.$memberConversationId, $channels, true);
        });
        $this->withHeaders($headers)
            ->getJson('/api/tenant/member-conversations')
            ->assertOk()
            ->assertJsonPath('data.0.unread_count', 0);
        $this->withHeaders($headers)
            ->postJson("/api/tenant/member-conversations/{$memberConversationId}/messages", [
                'body' => 'Admin response.',
            ])
            ->assertOk()
            ->assertJsonPath('messages.0.is_read', true)
            ->assertJsonPath('messages.1.is_read', false);

        Sanctum::actingAs($member, ['user']);
        $this->withHeaders($headers)
            ->getJson('/api/user/support/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.unread_count', 1);
        $this->withHeaders($headers)
            ->postJson("/api/user/support/conversations/{$memberConversationId}/read")
            ->assertOk()
            ->assertJsonPath('unread_count', 0);
        Sanctum::actingAs($admin, ['admin']);
        $this->withHeaders($headers)
            ->getJson("/api/tenant/member-conversations/{$memberConversationId}")
            ->assertOk()
            ->assertJsonPath('messages.1.is_read', true);

        Sanctum::actingAs($secondAdmin, ['admin']);
        $this->withHeaders($headers)
            ->getJson('/api/tenant/member-conversations')
            ->assertOk()
            ->assertJsonPath('data.0.unread_count', 2);

        $platformAdmin = User::withoutGlobalScopes()->forceCreate([
            'tenant_id' => null,
            'name' => 'Unread Platform Admin',
            'username' => 'unread-platform-admin',
            'email' => 'unread-platform-admin@example.test',
            'phone' => '01700000098',
            'token_no' => 999002,
            'role' => 'platform_admin',
            'status' => 'active',
            'password' => 'correct-password',
        ]);
        Sanctum::actingAs($admin, ['admin']);
        $platformConversationId = $this->withHeaders($headers)
            ->postJson('/api/tenant/support/conversations', [
                'subject' => 'Unread platform test',
                'body' => 'Tenant admin message.',
            ])
            ->assertCreated()
            ->json('id');

        Sanctum::actingAs($platformAdmin, ['platform_admin']);
        $this->getJson('/api/platform/support/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.unread_count', 1);
        $this->getJson('/api/platform/support/unread-count')
            ->assertOk()
            ->assertJsonPath('unread_count', 1);
        $this->postJson("/api/platform/support/conversations/{$platformConversationId}/read")
            ->assertOk()
            ->assertJsonPath('unread_count', 0);
        $this->postJson("/api/platform/support/conversations/{$platformConversationId}/messages", [
            'body' => 'Platform response.',
        ])->assertOk()
            ->assertJsonPath('messages.0.is_read', true)
            ->assertJsonPath('messages.1.is_read', false);

        Sanctum::actingAs($admin, ['admin']);
        $this->withHeaders($headers)
            ->getJson('/api/tenant/support/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.unread_count', 1);
        $this->withHeaders($headers)
            ->postJson("/api/tenant/support/conversations/{$platformConversationId}/read")
            ->assertOk()
            ->assertJsonPath('unread_count', 0);
        Sanctum::actingAs($platformAdmin, ['platform_admin']);
        $this->getJson("/api/platform/support/conversations/{$platformConversationId}")
            ->assertOk()
            ->assertJsonPath('messages.1.is_read', true);
    }

    // real bearer tokens on purpose: Sanctum::actingAs() signs a user in even on a route that has lost its auth middleware
    public function test_member_support_routes_require_a_signed_in_member(): void
    {
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];
        $this->withHeaders($headers)->getJson('/api/user/support/conversations')->assertUnauthorized();

        $member = $this->createUser('user', 'token-member');
        $token = $member->createToken('test', ['user'])->plainTextToken;
        $this->withHeaders($headers + ['Authorization' => 'Bearer '.$token])
            ->postJson('/api/user/support/conversations', ['subject' => 'Token chat', 'body' => 'Hello admin.'])
            ->assertCreated()
            ->assertJsonPath('messages.0.body', 'Hello admin.');
    }

    public function test_platform_admin_authorizes_its_support_channel_without_a_tenant_slug(): void
    {
        app(PusherConfiguration::class)->save('123456', 'test-key', 'test-secret', 'mt1', false, false);
        $admin = $this->createUser('admin', 'slugless-tenant-admin');
        app(TenantContext::class)->setPlatformContext();
        $platformAdmin = User::withoutGlobalScopes()->forceCreate([
            'tenant_id' => null,
            'name' => 'Platform Boss',
            'username' => 'channel-platform-admin',
            'email' => 'channel-platform-admin@example.test',
            'phone' => '01700000099',
            'token_no' => 999001,
            'role' => 'platform_admin',
            'status' => 'active',
            'password' => 'correct-password',
        ]);
        $this->assertNull($platformAdmin->tenant_id);
        $payload = ['socket_id' => '1234.5678', 'channel_name' => 'private-platform-support'];
        $platformToken = $platformAdmin->createToken('test', ['platform_admin'])->plainTextToken;
        $adminToken = $admin->createToken('test', ['admin'])->plainTextToken;
        $this->withoutHeader('X-Tenant-Slug'); // the platform panel sends none (the base test case adds one)

        $this->withHeaders(['Authorization' => 'Bearer '.$platformToken])
            ->postJson('/api/broadcasting/auth', $payload)
            ->assertOk()
            ->assertJsonStructure(['auth']);

        auth()->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$adminToken])
            ->postJson('/api/broadcasting/auth', $payload)
            ->assertStatus(400);
    }

    public function test_support_payloads_include_member_photos_and_tenant_logos(): void
    {
        $member = $this->createUser('user', 'avatar-member');
        $member->forceFill(['photo' => 'members/avatar-member.jpg'])->save();
        $admin = $this->createUser('admin', 'avatar-admin');
        $admin->forceFill(['photo' => 'admins/avatar-admin.jpg'])->save();
        AdminProfile::create([
            'shop_logo' => 'canteens/avatar-logo.png',
            'shop_name' => 'Avatar Canteen',
            'shop_address' => '1 Example Road',
            'shop_owner' => 'Canteen Owner',
            'username' => 'avatar-admin',
            'owner_phone' => '01700000001',
            'owner_email' => 'avatar-admin@example.test',
        ]);
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];

        Sanctum::actingAs($member, ['user']);
        $conversationId = $this->withHeaders($headers)
            ->postJson('/api/user/support/conversations', [
                'subject' => 'Avatar test',
                'body' => 'Member message.',
            ])
            ->assertCreated()
            ->json('id');
        $this->withHeaders($headers)
            ->getJson("/api/user/support/conversations/{$conversationId}")
            ->assertOk()
            ->assertJsonPath('messages.0.author.photo', 'members/avatar-member.jpg');

        Sanctum::actingAs($admin, ['admin']);
        $platformConversationId = $this->withHeaders($headers)
            ->postJson('/api/tenant/support/conversations', [
                'subject' => 'Tenant logo test',
                'body' => 'Tenant admin message.',
            ])
            ->assertCreated()
            ->json('id');

        app(TenantContext::class)->setPlatformContext();
        $platformAdmin = User::withoutGlobalScopes()->forceCreate([
            'tenant_id' => null,
            'name' => 'Avatar Platform Admin',
            'username' => 'avatar-platform-admin',
            'email' => 'avatar-platform-admin@example.test',
            'phone' => '01700000002',
            'token_no' => 999003,
            'role' => 'platform_admin',
            'status' => 'active',
            'password' => 'correct-password',
        ]);
        Sanctum::actingAs($platformAdmin, ['platform_admin']);
        $this->getJson('/api/platform/support/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.tenant.admin_profile.shop_logo', 'canteens/avatar-logo.png');
        $this->getJson("/api/platform/support/conversations/{$platformConversationId}")
            ->assertOk()
            ->assertJsonPath('tenant.admin_profile.shop_logo', 'canteens/avatar-logo.png')
            ->assertJsonPath('messages.0.author.photo', 'admins/avatar-admin.jpg');
    }

    public function test_sender_can_edit_and_both_participants_can_delete_one_or_many_messages(): void
    {
        Event::fake([SupportMessageSent::class]);
        app(PusherConfiguration::class)->save('123456', 'test-key', 'test-secret', 'mt1', false, false);
        $member = $this->createUser('user', 'delete-chat-member');
        $admin = $this->createUser('admin', 'delete-chat-admin');
        $otherAdmin = $this->createUser('admin', 'delete-chat-other-admin');
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];

        Sanctum::actingAs($member, ['user']);
        $created = $this->withHeaders($headers)
            ->postJson('/api/user/support/conversations', [
                'subject' => 'Edit and delete',
                'body' => 'Member message.',
            ])
            ->assertCreated();
        $conversationId = $created->json('id');
        $memberMessageId = $created->json('messages.0.id');

        Sanctum::actingAs($admin, ['admin']);
        $reply = $this->withHeaders($headers)
            ->postJson("/api/tenant/member-conversations/{$conversationId}/messages", [
                'body' => 'Admin reply.',
            ])
            ->assertOk();
        $adminMessageId = $reply->json('messages.1.id');
        $this->withHeaders($headers)
            ->patchJson("/api/tenant/member-conversations/{$conversationId}/messages/{$memberMessageId}", [
                'body' => 'Not the author.',
            ])
            ->assertNotFound();
        Sanctum::actingAs($otherAdmin, ['admin']);
        $this->withHeaders($headers)
            ->patchJson("/api/tenant/member-conversations/{$conversationId}/messages/{$adminMessageId}", [
                'body' => 'Not the author.',
            ])
            ->assertNotFound();

        Sanctum::actingAs($member, ['user']);
        $this->withHeaders($headers)
            ->patchJson("/api/user/support/conversations/{$conversationId}/messages/{$memberMessageId}", [
                'body' => 'Member message edited.',
            ])
            ->assertOk()
            ->assertJsonPath('messages.0.body', 'Member message edited.');
        $this->withHeaders($headers)
            ->deleteJson("/api/user/support/conversations/{$conversationId}/messages", [
                'message_ids' => [$adminMessageId],
                'delete_for' => 'me',
            ])
            ->assertOk()
            ->assertJsonCount(1, 'messages');

        Sanctum::actingAs($admin, ['admin']);
        $this->withHeaders($headers)
            ->getJson("/api/tenant/member-conversations/{$conversationId}")
            ->assertOk()
            ->assertJsonCount(2, 'messages');
        $this->withHeaders($headers)
            ->deleteJson("/api/tenant/member-conversations/{$conversationId}/messages", [
                'message_ids' => [$memberMessageId],
                'delete_for' => 'everyone',
            ])
            ->assertOk()
            ->assertJsonPath('messages.0.body', '')
            ->assertJsonStructure(['messages' => [['deleted_for_everyone_at']]]);

        Sanctum::actingAs($member, ['user']);
        $this->withHeaders($headers)
            ->getJson("/api/user/support/conversations/{$conversationId}")
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonStructure(['messages' => [['deleted_for_everyone_at']]]);

        Sanctum::actingAs($admin, ['admin']);
        $this->withHeaders($headers)
            ->deleteJson("/api/tenant/member-conversations/{$conversationId}/messages", [
                'message_ids' => [$memberMessageId, $adminMessageId],
                'delete_for' => 'everyone',
            ])
            ->assertOk()
            ->assertJsonCount(2, 'messages')
            ->assertJsonStructure(['messages' => [['deleted_for_everyone_at']]]);
        Event::assertDispatched(SupportMessageSent::class);
    }

    private function createUser(string $role, string $username, ?Tenant $tenant = null): User
    {
        return User::create([
            'tenant_id' => ($tenant ?? $this->tenant)->id,
            'name' => ucfirst(str_replace('-', ' ', $username)),
            'username' => $username,
            'email' => $username.'@example.test',
            'phone' => (string) random_int(1000000000, 9999999999),
            'token_no' => random_int(111111, 999999),
            'role' => $role,
            'status' => 'active',
            'password' => 'correct-password',
        ]);
    }
}
