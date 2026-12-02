<?php

namespace Tests\Feature;

use App\Models\PlatformIntegrationSetting;
use App\Models\User;
use App\Services\N8nAssistantConfiguration;
use App\Services\N8nAssistantService;
use App\Services\PusherConfiguration;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformIntegrationSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(TenantContext::class)->setPlatformContext();
        Sanctum::actingAs($this->createPlatformAdmin(), ['platform_admin']);
    }

    public function test_platform_admin_can_save_encrypted_secret_and_clear_it_without_exposing_it(): void
    {
        $this->getJson('/api/platform/settings/assistant-webhook')
            ->assertOk()
            ->assertJsonPath('webhook_url', '')
            ->assertJsonPath('secret_configured', false)
            ->assertJsonMissingPath('webhook_secret');

        $saveResponse = $this->putJson('/api/platform/settings/assistant-webhook', [
            'webhook_url' => 'https://n8n.example.com/webhook/canteen-assistant',
            'webhook_secret' => '  private-test-secret  ',
        ])
            ->assertOk()
            ->assertJsonPath('secret_configured', true)
            ->assertJsonMissingPath('webhook_secret');
        $this->assertStringNotContainsString('private-test-secret', $saveResponse->getContent());

        $storedSecret = PlatformIntegrationSetting::query()->findOrFail(1)->n8n_webhook_token;
        $this->assertNotSame('  private-test-secret  ', $storedSecret);
        $this->assertSame('  private-test-secret  ', Crypt::decryptString($storedSecret));

        $this->putJson('/api/platform/settings/assistant-webhook', [
            'webhook_url' => 'https://n8n.example.com/webhook/new-endpoint',
            'webhook_secret' => '',
        ])
            ->assertOk()
            ->assertJsonPath('secret_configured', true);
        $this->assertSame(
            '  private-test-secret  ',
            app(N8nAssistantConfiguration::class)->get()['webhook_token']
        );

        $this->putJson('/api/platform/settings/assistant-webhook', [
            'webhook_url' => 'https://n8n.example.com/webhook/new-endpoint',
            'webhook_secret' => '',
            'clear_webhook_secret' => true,
        ])
            ->assertOk()
            ->assertJsonPath('secret_configured', false);
        $this->assertNull(PlatformIntegrationSetting::query()->findOrFail(1)->n8n_webhook_token);
    }

    public function test_webhook_url_validation_is_returned_as_a_field_error(): void
    {
        $this->putJson('/api/platform/settings/assistant-webhook', [
            'webhook_url' => 'http://n8n.example.com/webhook/canteen-assistant',
            'webhook_secret' => '',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['webhook_url']);

        $this->assertDatabaseMissing('platform_integration_settings', ['id' => 1]);
    }

    public function test_only_platform_admins_can_access_webhook_settings(): void
    {
        Sanctum::actingAs(User::create([
            'tenant_id' => null,
            'name' => 'Regular User',
            'username' => 'regular-settings-user',
            'email' => 'regular-settings-user@example.test',
            'phone' => '01700000001',
            'token_no' => 876544,
            'role' => 'user',
            'status' => 'active',
            'password' => Hash::make('correct-password'),
        ]));

        $this->getJson('/api/platform/settings/assistant-webhook')->assertForbidden();
        $this->putJson('/api/platform/settings/assistant-webhook', [
            'webhook_url' => 'https://n8n.example.com/webhook/canteen-assistant',
        ])->assertForbidden();
        $this->getJson('/api/platform/settings/pusher')->assertForbidden();
        $this->putJson('/api/platform/settings/pusher', [
            'pusher_app_id' => '123456',
        ])->assertForbidden();
        $this->assertDatabaseMissing('platform_integration_settings', ['id' => 1]);
    }

    public function test_platform_admin_can_save_encrypted_pusher_secret_and_clear_it(): void
    {
        $this->getJson('/api/platform/settings/pusher')
            ->assertOk()
            ->assertJsonPath('source', 'environment')
            ->assertJsonMissingPath('app_secret');

        $saveResponse = $this->putJson('/api/platform/settings/pusher', [
            'pusher_app_id' => '123456',
            'pusher_app_key' => 'publicKey123',
            'pusher_app_secret' => '  private-pusher-secret  ',
            'pusher_app_cluster' => 'ap1',
        ])
            ->assertOk()
            ->assertJsonPath('source', 'platform')
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('secret_configured', true)
            ->assertJsonMissingPath('app_secret');
        $this->assertStringNotContainsString('private-pusher-secret', $saveResponse->getContent());

        $storedSecret = PlatformIntegrationSetting::query()->findOrFail(1)->pusher_app_secret;
        $this->assertNotSame('  private-pusher-secret  ', $storedSecret);
        $this->assertSame('  private-pusher-secret  ', Crypt::decryptString($storedSecret));

        $this->putJson('/api/platform/settings/pusher', [
            'pusher_app_id' => '123456',
            'pusher_app_key' => 'publicKey123',
            'pusher_app_secret' => '',
            'pusher_app_cluster' => 'ap1',
        ])
            ->assertOk()
            ->assertJsonPath('secret_configured', true);
        $this->assertSame(
            '  private-pusher-secret  ',
            app(PusherConfiguration::class)->get()['app_secret']
        );

        $this->putJson('/api/platform/settings/pusher', [
            'pusher_app_id' => '',
            'pusher_app_key' => '',
            'pusher_app_secret' => '',
            'pusher_app_cluster' => '',
            'clear_pusher_app_secret' => true,
        ])
            ->assertOk()
            ->assertJsonPath('enabled', false)
            ->assertJsonPath('secret_configured', false);
        $this->assertNull(PlatformIntegrationSetting::query()->findOrFail(1)->pusher_app_secret);
    }

    public function test_pusher_configuration_requires_complete_credentials_and_public_endpoint_hides_secret(): void
    {
        $this->putJson('/api/platform/settings/pusher', [
            'pusher_app_id' => '123456',
            'pusher_app_key' => 'publicKey123',
            'pusher_app_cluster' => 'ap1',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['pusher_app_secret']);

        app(PusherConfiguration::class)->save(
            '123456',
            'publicKey123',
            'server-only-secret',
            'ap1',
            false,
            false
        );

        $this->getJson('/api/broadcasting/config')
            ->assertOk()
            ->assertExactJson([
                'enabled' => true,
                'key' => 'publicKey123',
                'cluster' => 'ap1',
            ]);
    }

    public function test_broadcasting_configuration_is_available_without_a_tenant_context(): void
    {
        app(TenantContext::class)->clear();

        $this->getJson('/api/broadcasting/config')
            ->assertOk()
            ->assertJsonStructure(['enabled', 'key', 'cluster']);
    }

    public function test_platform_admin_can_return_to_environment_pusher_settings(): void
    {
        app(PusherConfiguration::class)->save('123456', 'publicKey123', 'secret-value', 'ap1', false, false);

        $this->putJson('/api/platform/settings/pusher', [
            'use_environment_settings' => true,
        ])
            ->assertOk()
            ->assertJsonPath('source', 'environment');

        $this->assertFalse(PlatformIntegrationSetting::query()->findOrFail(1)->pusher_settings_configured);
        $this->assertNull(PlatformIntegrationSetting::query()->findOrFail(1)->pusher_app_secret);
    }

    public function test_broadcast_auth_is_unavailable_without_configured_pusher_credentials(): void
    {
        $this->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-platform-support',
        ])
            ->assertStatus(503)
            ->assertJsonPath('message', 'Realtime broadcasting is not configured.');
    }

    public function test_assistant_webhook_can_be_used_without_a_shared_secret(): void
    {
        app(N8nAssistantConfiguration::class)->save(
            'https://n8n.example.com/webhook/canteen-assistant',
            null,
            true
        );
        Http::fake([
            'https://n8n.example.com/webhook/canteen-assistant' => Http::response([
                'type' => 'clarification',
                'message' => 'Please clarify your request.',
            ]),
        ]);

        app(N8nAssistantService::class)->reply([
            ['role' => 'user', 'content' => 'Help'],
        ], [], 'platform_admin');

        Http::assertSent(function (ClientRequest $request) {
            return !$request->hasHeader('Authorization');
        });
    }

    public function test_webhook_test_sends_the_saved_secret_without_trimming_it(): void
    {
        app(N8nAssistantConfiguration::class)->save(
            'https://n8n.example.com/webhook/canteen-assistant',
            'exact-secret-value',
            false
        );
        Http::fake([
            'https://n8n.example.com/webhook/canteen-assistant' => Http::response([
                'type' => 'clarification',
                'message' => 'Connection confirmed.',
            ]),
        ]);

        $this->postJson('/api/platform/settings/assistant-webhook/test')
            ->assertOk()
            ->assertJsonPath('message', 'The n8n webhook connection test succeeded.');

        Http::assertSent(function (ClientRequest $request) {
            $payload = $request->data();
            $latestMessage = $payload['messages'][array_key_last($payload['messages'])]['content'];

            return $request->hasHeader('Authorization', 'Bearer exact-secret-value')
                && str_contains($latestMessage, 'Connection test:')
                && str_contains($latestMessage, 'Do not prepare or perform any action.');
        });
    }

    private function createPlatformAdmin(): User
    {
        return User::create([
            'tenant_id' => null,
            'name' => 'Platform Settings Admin',
            'username' => 'platform-settings-admin',
            'email' => 'platform-settings-admin@example.test',
            'phone' => '01700000000',
            'token_no' => 876543,
            'role' => 'platform_admin',
            'status' => 'active',
            'password' => Hash::make('correct-password'),
        ]);
    }
}
