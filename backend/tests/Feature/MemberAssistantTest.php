<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MemberAssistantTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Assistant Test Canteen',
            'slug' => 'assistant-test-canteen',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($this->tenant);
        $this->activateSubscription();
    }

    public function test_member_can_request_an_faq_or_order_draft_without_sharing_identity_data(): void
    {
        $member = $this->createUser('user', 'assistant-member');
        Sanctum::actingAs($member, ['user']);
        $this->configureWebhook();

        $mealDate = now('Asia/Dhaka')->addDays(2)->toDateString();
        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'meal_order_draft',
                'message' => 'Please review this meal order before placing it.',
                'order_draft' => [
                    'meal_given_date' => $mealDate,
                    'lunch' => 1,
                    'dinner' => 0,
                    'parcel' => false,
                    'notes' => null,
                ],
            ]),
        ]);

        $response = $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/user/assistant/message', [
                'messages' => [
                    ['role' => 'user', 'content' => 'My phone is 01712345678 and email is member@example.test. Order lunch tomorrow.'],
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('type', 'meal_order_draft')
            ->assertJsonPath('order_draft.meal_given_date', $mealDate)
            ->assertJsonPath('order_draft.lunch', 1)
            ->assertJsonPath('order_draft.dinner', 0);

        Http::assertSent(function (ClientRequest $request) {
            $payload = $request->data();

            return $request->url() === 'https://n8n.example/webhook/canteen-assistant'
                && $request->hasHeader('Authorization', 'Bearer test-webhook-token')
                && $payload['messages'][0]['content']
                    === 'My phone is [redacted phone] and email is [redacted email]. Order lunch tomorrow.'
                && !array_key_exists('tenant_id', $payload)
                && !array_key_exists('user_id', $payload);
        });
    }

    public function test_invalid_order_draft_from_n8n_is_rejected(): void
    {
        $member = $this->createUser('user', 'invalid-assistant-draft');
        Sanctum::actingAs($member, ['user']);
        $this->configureWebhook();

        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'meal_order_draft',
                'message' => 'Order prepared.',
                'order_draft' => [
                    'meal_given_date' => now('Asia/Dhaka')->toDateString(),
                    'lunch' => 0,
                    'dinner' => 0,
                    'parcel' => false,
                ],
            ]),
        ]);

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/user/assistant/message', [
                'messages' => [['role' => 'user', 'content' => 'Order me a meal.']],
            ])
            ->assertStatus(502)
            ->assertJsonPath('message', 'The assistant service returned an invalid order draft.');
    }

    public function test_member_can_receive_a_validated_report_draft_without_running_the_report(): void
    {
        $member = $this->createUser('user', 'assistant-report-member');
        Sanctum::actingAs($member, ['user']);
        $this->configureWebhook();

        $fromDate = now('Asia/Dhaka')->subDays(30)->toDateString();
        $toDate = now('Asia/Dhaka')->toDateString();
        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'report_draft',
                'message' => 'Review the report period before generating it.',
                'report_draft' => [
                    'report_type' => 'meal_activity',
                    'from_date' => $fromDate,
                    'to_date' => $toDate,
                ],
            ]),
        ]);

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/user/assistant/message', [
                'messages' => [['role' => 'user', 'content' => 'Make a meal report for the last 30 days.']],
            ])
            ->assertOk()
            ->assertJsonPath('type', 'report_draft')
            ->assertJsonPath('report_draft.report_type', 'meal_activity')
            ->assertJsonPath('report_draft.from_date', $fromDate)
            ->assertJsonPath('report_draft.to_date', $toDate)
            ->assertJsonPath('order_draft', null);
    }

    public function test_assistant_requires_member_authentication_and_is_unavailable_without_webhook_configuration(): void
    {
        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/user/assistant/message', [
                'messages' => [['role' => 'user', 'content' => 'Where is the FAQ?']],
            ])
            ->assertUnauthorized();

        $member = $this->createUser('user', 'unconfigured-assistant');
        Sanctum::actingAs($member, ['user']);
        config([
            'services.n8n_assistant.webhook_url' => null,
            'services.n8n_assistant.webhook_token' => null,
        ]);

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/user/assistant/message', [
                'messages' => [['role' => 'user', 'content' => 'Where is the FAQ?']],
            ])
            ->assertStatus(503)
            ->assertJsonPath('message', 'The assistant is not configured yet.');
    }

    public function test_tenant_admin_cannot_use_the_member_assistant_endpoint(): void
    {
        $admin = $this->createUser('admin', 'assistant-admin');
        Sanctum::actingAs($admin, ['admin']);

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/user/assistant/message', [
                'messages' => [['role' => 'user', 'content' => 'Show member data.']],
            ])
            ->assertForbidden();
    }

    public function test_webhook_url_must_be_https_outside_localhost(): void
    {
        $member = $this->createUser('user', 'insecure-assistant');
        Sanctum::actingAs($member, ['user']);
        config([
            'services.n8n_assistant.webhook_url' => 'http://n8n.example/webhook/canteen-assistant',
            'services.n8n_assistant.webhook_token' => 'test-webhook-token',
        ]);
        Http::fake();

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/user/assistant/message', [
                'messages' => [['role' => 'user', 'content' => 'Where is the FAQ?']],
            ])
            ->assertStatus(503)
            ->assertJsonPath('message', 'The assistant webhook must use HTTPS.');

        Http::assertNothingSent();
    }

    private function configureWebhook(): void
    {
        config([
            'services.n8n_assistant.webhook_url' => 'https://n8n.example/webhook/canteen-assistant',
            'services.n8n_assistant.webhook_token' => 'test-webhook-token',
        ]);
    }

    private function activateSubscription(): void
    {
        $plan = SubscriptionPlan::create([
            'name' => 'Assistant Test Plan',
            'slug' => 'assistant-test-plan',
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

    private function createUser(string $role, string $username): User
    {
        return User::create([
            'tenant_id' => $this->tenant->id,
            'name' => ucfirst($username),
            'username' => $username,
            'email' => $username.'@example.test',
            'phone' => '01712345678',
            'token_no' => random_int(111111, 999999),
            'role' => $role,
            'status' => 'active',
            'password' => Hash::make('correct-password'),
        ]);
    }
}
