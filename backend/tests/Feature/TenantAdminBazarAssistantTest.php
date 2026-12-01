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

class TenantAdminBazarAssistantTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Tenant $otherTenant;
    private User $admin;
    private string $tenantSlug;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant('bazar-assistant');
        $this->otherTenant = $this->createTenant('other-bazar-assistant');
        app(TenantContext::class)->set($this->tenant);
        $plan = SubscriptionPlan::create([
            'name' => 'Bazar Assistant Plan',
            'slug' => 'bazar-assistant-plan',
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
        $this->admin = $this->createUser($this->tenant, 'admin', 'bazar-assistant-admin');
        $this->tenantSlug = $this->tenant->slug;
        Sanctum::actingAs($this->admin, ['admin']);
    }

    public function test_bazar_cost_changes_require_preview_confirmation_and_can_be_restored(): void
    {
        $date = now('Asia/Dhaka')->toDateString();
        $headers = ['X-Tenant-Slug' => $this->tenantSlug];
        $createDraft = $this->draft([
            'action' => 'create_bazar_cost',
            'date' => $date,
            'name' => 'Vegetables',
            'amount' => 650.50,
        ])->assertCreated()
            ->assertJsonPath('action', 'create_bazar_cost')
            ->assertJsonPath('name', 'Vegetables')
            ->assertJsonPath('amount', 650.5);
        $createDraftId = $createDraft->json('draft_id');

        $this->assertSame(0, DB::table('daily_bazar_costs')->count());
        $this->confirm($createDraftId)->assertOk()->assertJsonPath('message', 'Bazar cost recorded.');
        $this->assertDatabaseHas('daily_bazar_costs', [
            'tenant_id' => $this->tenant->id,
            'date' => $date,
            'name' => 'Vegetables',
            'amount' => 650.5,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseHas('assistant_action_audits', [
            'id' => $createDraftId,
            'status' => 'confirmed',
            'tenant_id' => $this->tenant->id,
        ]);
        $auditPayload = json_decode(
            DB::table('assistant_action_audits')->where('id', $createDraftId)->value('payload'),
            true
        );
        $this->assertArrayNotHasKey('name', $auditPayload);
        $this->assertArrayNotHasKey('amount', $auditPayload);
        $this->confirm($createDraftId)->assertStatus(409);

        $updateDraft = $this->draft([
            'action' => 'update_bazar_cost',
            'date' => $date,
            'name' => 'Fresh vegetables',
            'amount' => 725,
        ])->assertCreated()
            ->assertJsonPath('previous_name', 'Vegetables')
            ->assertJsonPath('previous_amount', 650.5);
        $this->assertDatabaseHas('daily_bazar_costs', [
            'tenant_id' => $this->tenant->id,
            'date' => $date,
            'name' => 'Vegetables',
        ]);
        $this->confirm($updateDraft->json('draft_id'))->assertOk();
        $this->assertDatabaseHas('daily_bazar_costs', [
            'tenant_id' => $this->tenant->id,
            'date' => $date,
            'name' => 'Fresh vegetables',
            'amount' => 725,
        ]);

        $archiveDraft = $this->draft([
            'action' => 'archive_bazar_cost',
            'date' => $date,
        ])->assertCreated();
        $this->confirm($archiveDraft->json('draft_id'))->assertOk()
            ->assertJsonPath('message', 'Bazar cost archived and can be restored.');
        $this->assertNotNull(DB::table('daily_bazar_costs')->where('tenant_id', $this->tenant->id)->value('deleted_at'));
        $this->withHeaders($headers)->getJson('/api/GetAllBazarCost')->assertOk()->assertJsonCount(0);

        $restoreDraft = $this->draft([
            'action' => 'restore_bazar_cost',
            'date' => $date,
        ])->assertCreated();
        $this->confirm($restoreDraft->json('draft_id'))->assertOk()
            ->assertJsonPath('message', 'Bazar cost restored.');
        $this->assertDatabaseHas('daily_bazar_costs', [
            'tenant_id' => $this->tenant->id,
            'date' => $date,
            'deleted_at' => null,
        ]);
        $this->withHeaders($headers)->getJson('/api/GetAllBazarCost')->assertOk()->assertJsonCount(1);
    }

    public function test_bazar_cost_report_is_tenant_scoped_and_excludes_archived_entries(): void
    {
        $date = now('Asia/Dhaka')->subDay()->toDateString();
        $archivedDate = now('Asia/Dhaka')->subDays(2)->toDateString();
        $ownId = $this->createCost($this->tenant, $date, 'Rice', 1200);
        $this->createCost($this->otherTenant, $date, 'Other tenant cost', 9000);
        $archivedId = $this->createCost($this->tenant, $archivedDate, 'Archived cost', 450, now());
        $period = [
            'from_date' => $archivedDate,
            'to_date' => $date,
        ];

        $this->withHeader('X-Tenant-Slug', $this->tenantSlug)
            ->postJson('/api/tenant/assistant/report', ['report_type' => 'bazar_costs'] + $period)
            ->assertOk()
            ->assertJsonPath('totals.entry_count', 1)
            ->assertJsonPath('totals.total_amount', 1200)
            ->assertJsonPath('rows.0.name', 'Rice')
            ->assertJsonMissing(['name' => 'Other tenant cost'])
            ->assertJsonMissing(['name' => 'Archived cost']);

        $this->assertDatabaseHas('daily_bazar_costs', ['id' => $ownId]);
        $this->assertDatabaseHas('daily_bazar_costs', ['id' => $archivedId]);
    }

    public function test_bazar_cost_draft_rejects_other_tenant_cost_dates_and_expired_drafts(): void
    {
        $date = now('Asia/Dhaka')->toDateString();
        $this->createCost($this->otherTenant, $date, 'Other tenant market', 100);

        $draft = $this->draft([
            'action' => 'create_bazar_cost',
            'date' => $date,
            'name' => 'Own tenant market',
            'amount' => 200,
        ])->assertCreated();
        $draftId = $draft->json('draft_id');
        DB::table('assistant_action_audits')
            ->where('id', $draftId)
            ->update(['expires_at' => now()->subMinute()]);

        $this->confirm($draftId)->assertStatus(410);
        $this->assertSame(0, DB::table('daily_bazar_costs')->where('tenant_id', $this->tenant->id)->count());
        $this->assertDatabaseHas('assistant_action_audits', ['id' => $draftId, 'status' => 'expired']);
        $payload = json_decode(DB::table('assistant_action_audits')->where('id', $draftId)->value('payload'), true);
        $this->assertSame([], $payload);

        $this->draft([
            'action' => 'create_bazar_cost',
            'date' => now('Asia/Dhaka')->subDay()->toDateString(),
            'name' => 'Backdated cost',
            'amount' => 200,
        ])->assertUnprocessable();
        $this->draft([
            'action' => 'create_bazar_cost',
            'date' => $date,
            'name' => 'Unsupported precision',
            'amount' => 10.501,
        ])->assertUnprocessable();
    }

    public function test_tenant_assistant_accepts_only_valid_bazar_cost_drafts_from_n8n(): void
    {
        $date = now('Asia/Dhaka')->toDateString();
        config([
            'services.n8n_assistant.webhook_url' => 'https://n8n.example/webhook/canteen-assistant',
            'services.n8n_assistant.webhook_token' => 'test-webhook-token',
        ]);
        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'action_draft',
                'message' => 'Review the bazar cost before saving.',
                'order_draft' => null,
                'report_draft' => null,
                'action_draft' => [
                    'action' => 'create_bazar_cost',
                    'date' => $date,
                    'name' => 'Vegetables',
                    'amount' => 650.5,
                ],
            ]),
        ]);

        $this->withHeader('X-Tenant-Slug', $this->tenantSlug)
            ->postJson('/api/tenant/assistant/message', [
                'messages' => [['role' => 'user', 'content' => 'Record 650.50 BDT for vegetables today.']],
            ])
            ->assertOk()
            ->assertJsonPath('type', 'action_draft')
            ->assertJsonPath('action_draft.action', 'create_bazar_cost')
            ->assertJsonPath('action_draft.date', $date)
            ->assertJsonPath('action_draft.amount', 650.5);

        Http::assertSent(function (ClientRequest $request) {
            $context = $request->data()['context'];

            return $context['panel'] === 'tenant_admin'
                && in_array('manage_bazar_costs', $context['capabilities'], true)
                && !array_key_exists('tenant_id', $request->data())
                && !array_key_exists('user_id', $request->data());
        });

    }

    public function test_tenant_assistant_rejects_unapproved_actions_from_n8n(): void
    {
        config([
            'services.n8n_assistant.webhook_url' => 'https://n8n.example/webhook/canteen-assistant',
            'services.n8n_assistant.webhook_token' => 'test-webhook-token',
        ]);
        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'action_draft',
                'message' => 'This action is not approved.',
                'order_draft' => null,
                'report_draft' => null,
                'action_draft' => [
                    'action' => 'delete_member',
                    'date' => now('Asia/Dhaka')->toDateString(),
                    'name' => null,
                    'amount' => null,
                ],
            ]),
        ]);

        $this->withHeader('X-Tenant-Slug', $this->tenantSlug)
            ->postJson('/api/tenant/assistant/message', [
                'messages' => [['role' => 'user', 'content' => 'Delete a member.']],
            ])
            ->assertStatus(502);
    }

    private function draft(array $payload)
    {
        return $this->withHeader('X-Tenant-Slug', $this->tenantSlug)
            ->postJson('/api/tenant/assistant/bazar-costs/drafts', $payload);
    }

    private function confirm(string $draftId)
    {
        return $this->withHeader('X-Tenant-Slug', $this->tenantSlug)
            ->postJson("/api/tenant/assistant/bazar-costs/drafts/{$draftId}/confirm");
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

    private function createCost(Tenant $tenant, string $date, string $name, float $amount, mixed $deletedAt = null): int
    {
        return DB::table('daily_bazar_costs')->insertGetId([
            'tenant_id' => $tenant->id,
            'date' => $date,
            'year' => (int) substr($date, 0, 4),
            'month' => \Illuminate\Support\Carbon::parse($date)->format('F'),
            'name' => $name,
            'amount' => $amount,
            'deleted_at' => $deletedAt,
        ]);
    }
}
