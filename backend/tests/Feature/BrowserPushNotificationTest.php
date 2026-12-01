<?php

namespace Tests\Feature;

use App\Models\PushSubscription;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BrowserPushNotificationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Browser Push Canteen',
            'slug' => 'browser-push-canteen',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($this->tenant);
        config([
            'push.vapid.public_key' => 'test-public-key',
            'push.vapid.private_key' => 'test-private-key',
            'push.vapid.subject' => 'mailto:push@example.test',
        ]);
    }

    public function test_tenant_subscription_is_owned_by_the_authenticated_user_and_endpoint_is_encrypted(): void
    {
        $member = $this->createUser('member');
        $otherMember = $this->createUser('other-member');
        $endpoint = 'https://fcm.googleapis.com/fcm/send/member-subscription';
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];
        $payload = $this->subscriptionPayload($endpoint);

        Sanctum::actingAs($member, ['user']);
        $this->withHeaders($headers)
            ->postJson('/api/push/subscription', $payload)
            ->assertCreated()
            ->assertJson(['enabled' => true]);

        $subscription = PushSubscription::query()->firstOrFail();
        $this->assertSame($endpoint, $subscription->endpoint);
        $this->assertNotSame($endpoint, DB::table('push_subscriptions')->value('endpoint'));
        $this->assertSame($member->id, $subscription->user_id);
        $this->assertSame($this->tenant->id, $subscription->tenant_id);

        Sanctum::actingAs($otherMember, ['user']);
        $this->withHeaders($headers)
            ->postJson('/api/push/subscription/status', ['endpoint' => $endpoint])
            ->assertOk()
            ->assertJson(['enabled' => false]);
        $this->withHeaders($headers)
            ->deleteJson('/api/push/subscription', ['endpoint' => $endpoint])
            ->assertOk()
            ->assertJson(['enabled' => false]);
        $this->assertDatabaseCount('push_subscriptions', 1);

        $this->withHeaders($headers)
            ->postJson('/api/push/subscription', $payload)
            ->assertCreated();
        $this->assertDatabaseCount('push_subscriptions', 2);
        $this->withHeaders($headers)
            ->postJson('/api/push/subscription/status', ['endpoint' => $endpoint])
            ->assertOk()
            ->assertJson(['enabled' => true]);
        $this->withHeaders($headers)
            ->deleteJson('/api/push/subscription', ['endpoint' => $endpoint])
            ->assertOk()
            ->assertJson(['enabled' => false]);
        $this->assertDatabaseCount('push_subscriptions', 1);
        $this->assertDatabaseHas('push_subscriptions', ['user_id' => $member->id]);

        Sanctum::actingAs($member, ['user']);
        $this->withHeaders($headers)
            ->postJson('/api/push/subscription/status', ['endpoint' => $endpoint])
            ->assertOk()
            ->assertJson(['enabled' => true]);
        $this->withHeaders($headers)
            ->deleteJson('/api/push/subscription', ['endpoint' => $endpoint])
            ->assertOk()
            ->assertJson(['enabled' => false]);
        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_subscription_endpoint_must_be_https_and_use_a_supported_push_provider(): void
    {
        $member = $this->createUser('restricted-endpoint');
        Sanctum::actingAs($member, ['user']);

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/push/subscription', $this->subscriptionPayload('https://attacker.example/push'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('endpoint');
        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/push/subscription', $this->subscriptionPayload('http://fcm.googleapis.com/push'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('endpoint');
        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_platform_subscription_is_tenantless_and_public_key_is_available_without_tenant_context(): void
    {
        app(TenantContext::class)->setPlatformContext();
        $platformAdmin = User::create([
            'tenant_id' => null,
            'name' => 'Platform Push Admin',
            'username' => 'platform-push-admin',
            'email' => 'platform-push-admin@example.test',
            'phone' => '01700000000',
            'token_no' => 999001,
            'role' => 'platform_admin',
            'status' => 'active',
            'password' => 'correct-password',
        ]);
        Sanctum::actingAs($platformAdmin, ['platform_admin']);

        $this->postJson('/api/platform/push/subscription', $this->subscriptionPayload(
            'https://fcm.googleapis.com/fcm/send/platform-subscription'
        ))
            ->assertCreated()
            ->assertJson(['enabled' => true]);

        $this->assertDatabaseHas('push_subscriptions', [
            'user_id' => $platformAdmin->id,
            'tenant_id' => null,
        ]);
        $this->getJson('/api/push/vapid-public-key')
            ->assertOk()
            ->assertJson(['publicKey' => 'test-public-key']);
    }

    private function createUser(string $username): User
    {
        return User::create([
            'tenant_id' => $this->tenant->id,
            'name' => $username,
            'username' => $username,
            'email' => $username.'@example.test',
            'phone' => (string) random_int(1000000000, 9999999999),
            'token_no' => random_int(111111, 999999),
            'role' => 'user',
            'status' => 'active',
            'password' => 'correct-password',
        ]);
    }

    private function subscriptionPayload(string $endpoint): array
    {
        return [
            'endpoint' => $endpoint,
            'keys' => [
                'p256dh' => rtrim(strtr(base64_encode(str_repeat('p', 65)), '+/', '-_'), '='),
                'auth' => rtrim(strtr(base64_encode(str_repeat('a', 16)), '+/', '-_'), '='),
            ],
            'contentEncoding' => 'aes128gcm',
        ];
    }
}
