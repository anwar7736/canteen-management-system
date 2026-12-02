<?php

namespace Tests\Feature;

use App\Events\SupportMessageSent;
use App\Events\SupportTypingStatus;
use Illuminate\Broadcasting\PrivateChannel;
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

        Sanctum::actingAs($otherMember, ['user']);
        $this->withHeaders($headers)
            ->postJson('/api/broadcasting/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => "private-support-conversations.{$conversationId}",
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
