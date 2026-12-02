<?php

namespace Tests\Feature;

use App\Events\TenantDataChanged;
use App\Events\UserAccessRevoked;
use App\Services\PusherConfiguration;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantFaq;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TenantAdminAssistantTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Tenant $otherTenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant('tenant-admin-assistant');
        $this->otherTenant = $this->createTenant('other-admin-assistant');
        app(TenantContext::class)->set($this->tenant);
        $plan = SubscriptionPlan::create([
            'name' => 'Tenant Assistant Plan',
            'slug' => 'tenant-assistant-plan',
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

    public function test_tenant_admin_uses_only_its_faqs_and_sends_no_identity_to_n8n(): void
    {
        $admin = $this->createUser($this->tenant, 'admin', 'tenant-assistant-admin');
        TenantFaq::create([
            'question' => 'When is lunch?',
            'answer' => 'Check the published daily menu.',
            'is_active' => true,
            'sort_order' => 0,
        ]);
        DB::table('tenant_faqs')->insert([
            'tenant_id' => $this->otherTenant->id,
            'question' => 'Other tenant secret',
            'answer' => 'Do not expose this.',
            'is_active' => true,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Sanctum::actingAs($admin, ['admin']);
        $this->configureWebhook();
        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'faq',
                'message' => 'Check the published daily menu.',
                'order_draft' => null,
                'report_draft' => null,
            ]),
        ]);

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/tenant/assistant/message', [
                'messages' => [[
                    'role' => 'user',
                    'content' => 'What time is lunch? My phone is 01712345678.',
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('type', 'faq')
            ->assertJsonPath('message', 'Check the published daily menu.');

        Http::assertSent(function (ClientRequest $request) {
            $payload = $request->data();
            $faqs = $payload['context']['faq_entries'];

            return $payload['context']['panel'] === 'tenant_admin'
                && count($faqs) === 1
                && $faqs[0]['question'] === 'When is lunch?'
                && !array_key_exists('tenant_id', $payload)
                && !array_key_exists('user_id', $payload)
                && $payload['messages'][0]['content'] === 'What time is lunch? My phone is [redacted phone].';
        });
    }

    public function test_admin_assistant_rejects_member_order_actions(): void
    {
        $admin = $this->createUser($this->tenant, 'admin', 'tenant-assistant-no-orders');
        Sanctum::actingAs($admin, ['admin']);
        $this->configureWebhook();
        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'meal_order_draft',
                'message' => 'Order prepared.',
                'order_draft' => [
                    'meal_given_date' => now('Asia/Dhaka')->addDay()->toDateString(),
                    'lunch' => 1,
                    'dinner' => 0,
                    'parcel' => false,
                    'notes' => null,
                ],
                'report_draft' => null,
            ]),
        ]);

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/tenant/assistant/message', [
                'messages' => [['role' => 'user', 'content' => 'Order lunch.']],
            ])
            ->assertStatus(502);
    }

    public function test_member_list_action_is_tenant_scoped_paginated_and_not_sent_to_n8n(): void
    {
        $admin = $this->createUser($this->tenant, 'admin', 'tenant-assistant-member-list-admin');
        $members = [];
        for ($index = 1; $index <= 26; $index++) {
            $members[] = $this->createUser($this->tenant, 'user', 'tenant-assistant-list-'.$index);
        }
        $outsideMember = $this->createUser($this->otherTenant, 'user', 'outside-assistant-list');
        Sanctum::actingAs($admin, ['admin']);
        $this->configureWebhook();
        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'action_draft',
                'message' => 'I will show the members in your workspace.',
                'order_draft' => null,
                'report_draft' => null,
                'action_draft' => ['action' => 'list_members'],
            ]),
        ]);

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/tenant/assistant/message', [
                'messages' => [['role' => 'user', 'content' => 'List the members.']],
            ])
            ->assertOk()
            ->assertJsonPath('action_draft.action', 'list_members')
            ->assertJsonMissing(['email' => $members[0]->email]);

        Http::assertSent(function (ClientRequest $request) use ($members, $outsideMember) {
            $serializedPayload = json_encode($request->data(), JSON_THROW_ON_ERROR);

            return !str_contains($serializedPayload, $members[0]->name)
                && !str_contains($serializedPayload, $members[0]->email)
                && !str_contains($serializedPayload, $outsideMember->name)
                && !str_contains($serializedPayload, $outsideMember->email);
        });

        $headers = ['X-Tenant-Slug' => $this->tenant->slug];
        $this->withHeaders($headers)
            ->getJson('/api/tenant/assistant/members?page=1')
            ->assertOk()
            ->assertJsonPath('total', 26)
            ->assertJsonCount(25, 'data')
            ->assertJsonMissing(['email' => $outsideMember->email])
            ->assertJsonMissingPath('data.0.password');

        $this->withHeaders($headers)
            ->getJson('/api/tenant/assistant/members?page=2')
            ->assertOk()
            ->assertJsonPath('total', 26)
            ->assertJsonCount(1, 'data');
    }

    public function test_member_cannot_access_tenant_admin_member_directory(): void
    {
        $member = $this->createUser($this->tenant, 'user', 'tenant-assistant-member-list-denied');
        Sanctum::actingAs($member, ['user']);

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->getJson('/api/tenant/assistant/members')
            ->assertForbidden();
    }

    public function test_member_status_change_requires_confirmation_is_reversible_and_revokes_tokens(): void
    {
        Event::fake([TenantDataChanged::class, UserAccessRevoked::class]);
        $pusherConfiguration = \Mockery::mock(PusherConfiguration::class);
        $pusherConfiguration->shouldReceive('apply')->andReturn(true);
        $this->app->instance(PusherConfiguration::class, $pusherConfiguration);

        $admin = $this->createUser($this->tenant, 'admin', 'tenant-assistant-status-admin');
        $member = $this->createUser($this->tenant, 'user', 'tenant-assistant-status-member');
        $otherMember = $this->createUser($this->otherTenant, 'user', 'outside-assistant-status-member');
        Sanctum::actingAs($admin, ['admin']);
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];
        $token = $member->createToken('member-device')->accessToken;

        $draft = $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/members/status-drafts', [
                'member_id' => $member->id,
                'status' => 'inactive',
            ])
            ->assertCreated()
            ->assertJsonPath('name', $member->name)
            ->assertJsonPath('previous_status', 'active')
            ->assertJsonPath('status', 'inactive');

        $draftId = $draft->json('draft_id');
        $this->assertSame('active', $member->fresh()->status);
        $this->withHeaders($headers)
            ->postJson("/api/tenant/assistant/members/status-drafts/{$draftId}/confirm")
            ->assertOk()
            ->assertJsonPath('status', 'inactive');
        $this->assertSame('inactive', $member->fresh()->status);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->id]);
        Event::assertDispatched(TenantDataChanged::class, fn (TenantDataChanged $event) => $event->tenantSlug === $this->tenant->slug);
        Event::assertDispatched(
            UserAccessRevoked::class,
            fn (UserAccessRevoked $event) => $event->userId === (int) $member->id && $event->reason === 'suspended'
        );

        $auditPayload = json_decode(
            DB::table('assistant_action_audits')->where('id', $draftId)->value('payload'),
            true
        );
        $this->assertSame(['change_sha256'], array_keys($auditPayload));
        $this->withHeaders($headers)
            ->postJson("/api/tenant/assistant/members/status-drafts/{$draftId}/confirm")
            ->assertStatus(409);

        $restoreDraft = $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/members/status-drafts', [
                'member_id' => $member->id,
                'status' => 'active',
            ])
            ->assertCreated()
            ->assertJsonPath('previous_status', 'inactive')
            ->assertJsonPath('status', 'active');
        $restoreDraftId = $restoreDraft->json('draft_id');
        $this->withHeaders($headers)
            ->postJson("/api/tenant/assistant/members/status-drafts/{$restoreDraftId}/confirm")
            ->assertOk()
            ->assertJsonPath('status', 'active');
        $this->assertSame('active', $member->fresh()->status);

        $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/members/status-drafts', [
                'member_id' => $otherMember->id,
                'status' => 'inactive',
            ])
            ->assertNotFound();
    }

    public function test_status_intent_is_validated_and_member_identifiers_are_redacted_before_n8n(): void
    {
        $admin = $this->createUser($this->tenant, 'admin', 'tenant-assistant-status-intent-admin');
        $member = $this->createUser($this->tenant, 'user', 'tenant-assistant-status-intent-member');
        Sanctum::actingAs($admin, ['admin']);
        $this->configureWebhook();
        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'action_draft',
                'message' => 'Choose the member locally to deactivate them.',
                'order_draft' => null,
                'report_draft' => null,
                'action_draft' => [
                    'action' => 'set_member_status',
                    'status' => 'inactive',
                ],
            ]),
        ]);

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/tenant/assistant/message', [
                'messages' => [[
                    'role' => 'user',
                    'content' => "Set {$member->name} ({$member->username}, token {$member->token_no}) inactive.",
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('action_draft.action', 'set_member_status')
            ->assertJsonPath('action_draft.status', 'inactive');

        Http::assertSent(function (ClientRequest $request) use ($member) {
            $payload = json_encode($request->data(), JSON_THROW_ON_ERROR);

            return !str_contains($payload, $member->name)
                && !str_contains($payload, $member->username)
                && !str_contains($payload, (string) $member->token_no)
                && str_contains($payload, '[redacted member]');
        });
    }

    public function test_tenant_admin_reports_aggregate_only_current_tenant_rows(): void
    {
        $admin = $this->createUser($this->tenant, 'admin', 'tenant-assistant-report-admin');
        $member = $this->createUser($this->tenant, 'user', 'tenant-assistant-report-member');
        $otherMember = $this->createUser($this->otherTenant, 'user', 'outside-assistant-report-member');
        $date = now('Asia/Dhaka')->subDays(2)->toDateString();
        DB::table('order_meals')->insert([
            $this->orderRow($this->tenant, $member, $date, 1, 2, 300),
            $this->orderRow($this->otherTenant, $otherMember, $date, 5, 5, 1000),
        ]);
        DB::table('payments')->insert([
            $this->paymentRow($this->tenant, $member, $date, 'Complete', 500),
            $this->paymentRow($this->tenant, $member, $date, 'Pending', 200),
            $this->paymentRow($this->otherTenant, $otherMember, $date, 'Complete', 9000),
        ]);
        Sanctum::actingAs($admin, ['admin']);
        $period = [
            'from_date' => now('Asia/Dhaka')->subDays(3)->toDateString(),
            'to_date' => now('Asia/Dhaka')->toDateString(),
        ];
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];

        $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/report', ['report_type' => 'meal_activity'] + $period)
            ->assertOk()
            ->assertJsonPath('totals.order_count', 1)
            ->assertJsonPath('totals.lunch_quantity', 1)
            ->assertJsonPath('totals.dinner_quantity', 2)
            ->assertJsonPath('totals.order_amount', 300)
            ->assertJsonMissingPath('rows.0.user_id');

        $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/report', ['report_type' => 'payment_summary'] + $period)
            ->assertOk()
            ->assertJsonPath('totals.payment_count', 2)
            ->assertJsonPath('totals.settled_amount', 500)
            ->assertJsonPath('totals.other_amount', 200)
            ->assertJsonMissingPath('rows.0.token_no');
    }

    public function test_tenant_admin_payment_diagnosis_is_tenant_scoped_and_read_only(): void
    {
        $admin = $this->createUser($this->tenant, 'admin', 'tenant-assistant-payment-admin');
        $member = $this->createUser($this->tenant, 'user', 'tenant-assistant-payment-member');
        $otherMember = $this->createUser($this->otherTenant, 'user', 'outside-assistant-payment-member');
        $paymentId = $this->createPayment($this->tenant, $member, 'Pending', 500);
        $otherPaymentId = $this->createPayment($this->otherTenant, $otherMember, 'Complete', 9000);
        Sanctum::actingAs($admin, ['admin']);
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];

        $this->withHeaders($headers)
            ->getJson('/api/tenant/assistant/payments')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $paymentId)
            ->assertJsonPath('0.token_no', (string) $member->token_no)
            ->assertJsonMissingPath('0.transaction_id')
            ->assertJsonMissingPath('0.email')
            ->assertJsonMissingPath('0.phone');

        $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/payment-diagnose', [
                'payment_id' => $paymentId,
                'issue_type' => 'pending_too_long',
            ])
            ->assertOk()
            ->assertJsonPath('payment.status', 'Pending')
            ->assertJsonPath('payment.amount', 500)
            ->assertJsonPath('support_path', '/admin/make_payment');

        $this->assertSame('Pending', DB::table('payments')->where('id', $paymentId)->value('status'));
        $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/payment-diagnose', [
                'payment_id' => $otherPaymentId,
                'issue_type' => 'other',
            ])
            ->assertNotFound();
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

    private function createUser(Tenant $tenant, string $role, string $username): User
    {
        return User::create([
            'tenant_id' => $tenant->id,
            'name' => ucfirst($username),
            'username' => $username,
            'email' => $username.'@example.test',
            'phone' => '017'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'token_no' => random_int(111111, 999999),
            'role' => $role,
            'status' => 'active',
            'password' => Hash::make('correct-password'),
        ]);
    }

    private function orderRow(Tenant $tenant, User $member, string $date, int $lunch, int $dinner, int $amount): array
    {
        return [
            'tenant_id' => $tenant->id,
            'user_id' => $member->id,
            'token_no' => $member->token_no,
            'lunch' => $lunch,
            'lunch_amount' => 100 * $lunch,
            'dinner' => $dinner,
            'dinner_amount' => 100 * $dinner,
            'total_meal' => $lunch + $dinner,
            'delivery_charge' => 0,
            'total_amount' => $amount,
            'is_parcel' => 'No',
            'status' => 'Processing',
            'meal_given_date' => $date,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function paymentRow(Tenant $tenant, User $member, string $date, string $status, int $amount): array
    {
        return [
            'tenant_id' => $tenant->id,
            'year' => (int) substr($date, 0, 4),
            'month' => \Illuminate\Support\Carbon::parse($date)->format('F'),
            'name' => $member->name,
            'token_no' => (string) $member->token_no,
            'email' => $member->email,
            'phone' => $member->phone,
            'amount' => $amount,
            'address' => 'Private address',
            'transaction_id' => 'TENANT-REPORT-'.uniqid(),
            'status' => $status,
            'currency' => 'BDT',
            'payment_date' => $date,
            'payment_time' => '12:00:00',
        ];
    }

    private function createPayment(Tenant $tenant, User $member, string $status, int $amount): int
    {
        return DB::table('payments')->insertGetId($this->paymentRow(
            $tenant,
            $member,
            now('Asia/Dhaka')->toDateString(),
            $status,
            $amount
        ));
    }
}
