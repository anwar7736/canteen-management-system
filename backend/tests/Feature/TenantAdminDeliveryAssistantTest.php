<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantDeliverySetting;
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

class TenantAdminDeliveryAssistantTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Tenant $otherTenant;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant('delivery-assistant');
        $this->otherTenant = $this->createTenant('other-delivery-assistant');
        app(TenantContext::class)->set($this->tenant);
        $plan = SubscriptionPlan::create([
            'name' => 'Delivery Assistant Plan',
            'slug' => 'delivery-assistant-plan',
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
        $this->admin = $this->createUser($this->tenant, 'admin', 'delivery-assistant-admin');
        Sanctum::actingAs($this->admin, ['admin']);
    }

    public function test_delivery_rate_updates_require_a_preview_and_reject_stale_values(): void
    {
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];
        $draft = $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/delivery/drafts', [
                'action' => 'update_delivery_rate',
                'default_charge' => 25,
            ])
            ->assertCreated()
            ->assertJsonPath('previous.default_charge', 10)
            ->assertJsonPath('next.default_charge', 25);
        $draftId = $draft->json('draft_id');

        $this->assertDatabaseHas('tenant_delivery_settings', [
            'tenant_id' => $this->tenant->id,
            'default_charge' => 10,
        ]);
        TenantDeliverySetting::query()->firstOrCreate([], ['default_charge' => 10])->update(['default_charge' => 15]);
        $this->withHeaders($headers)
            ->postJson("/api/tenant/assistant/delivery/drafts/{$draftId}/confirm")
            ->assertStatus(409);

        $freshDraftId = $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/delivery/drafts', [
                'action' => 'update_delivery_rate',
                'default_charge' => 25,
            ])
            ->assertCreated()
            ->json('draft_id');
        $this->withHeaders($headers)
            ->postJson("/api/tenant/assistant/delivery/drafts/{$freshDraftId}/confirm")
            ->assertOk()
            ->assertJsonPath('message', 'Default delivery charge updated.');
        $this->assertDatabaseHas('tenant_delivery_settings', [
            'tenant_id' => $this->tenant->id,
            'default_charge' => 25,
        ]);
    }

    public function test_partner_create_update_and_status_change_are_previewed_audited_and_reversible(): void
    {
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];
        $createDraft = $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/delivery/drafts', [
                'action' => 'create_delivery_partner',
                'name' => 'Local Courier',
                'phone' => '01711111111',
            ])
            ->assertCreated()
            ->assertJsonPath('previous', null)
            ->assertJsonPath('next.name', 'Local Courier')
            ->assertJsonPath('next.status', 'active');
        $createDraftId = $createDraft->json('draft_id');
        $this->withHeaders($headers)
            ->postJson("/api/tenant/assistant/delivery/drafts/{$createDraftId}/confirm")
            ->assertOk()
            ->assertJsonPath('message', 'Delivery partner added.');

        $partner = DeliveryPartner::query()->sole();
        $this->assertSame('Local Courier', $partner->name);
        $this->assertSame('01711111111', $partner->phone);
        $auditPayload = json_decode(
            DB::table('assistant_action_audits')->where('id', $createDraftId)->value('payload'),
            true
        );
        $this->assertArrayNotHasKey('phone', $auditPayload);

        $updateDraft = $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/delivery/drafts', [
                'action' => 'update_delivery_partner',
                'partner_id' => $partner->id,
                'name' => 'Local Courier Express',
                'phone' => '01722222222',
                'status' => 'inactive',
            ])
            ->assertCreated()
            ->assertJsonPath('previous.phone', '01711111111')
            ->assertJsonPath('next.name', 'Local Courier Express')
            ->assertJsonPath('next.status', 'inactive');
        $updateDraftId = $updateDraft->json('draft_id');
        $this->withHeaders($headers)
            ->postJson("/api/tenant/assistant/delivery/drafts/{$updateDraftId}/confirm")
            ->assertOk()
            ->assertJsonPath('message', 'Delivery partner updated.');
        $this->assertDatabaseHas('delivery_partners', [
            'id' => $partner->id,
            'tenant_id' => $this->tenant->id,
            'phone' => '01722222222',
            'status' => 'inactive',
        ]);

        $restoreDraftId = $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/delivery/drafts', [
                'action' => 'set_delivery_partner_status',
                'partner_id' => $partner->id,
                'status' => 'active',
            ])
            ->assertCreated()
            ->assertJsonPath('previous.status', 'inactive')
            ->assertJsonPath('next.status', 'active')
            ->json('draft_id');
        $this->withHeaders($headers)
            ->postJson("/api/tenant/assistant/delivery/drafts/{$restoreDraftId}/confirm")
            ->assertOk()
            ->assertJsonPath('message', 'Delivery partner status updated.');
        $this->assertDatabaseHas('delivery_partners', [
            'id' => $partner->id,
            'status' => 'active',
        ]);
    }

    public function test_partner_drafts_are_tenant_scoped_and_invalid_rates_are_rejected(): void
    {
        app(TenantContext::class)->set($this->otherTenant);
        $otherPartner = DeliveryPartner::create([
            'name' => 'Other tenant courier',
            'phone' => '01733333333',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($this->tenant);
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];

        $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/delivery/drafts', [
                'action' => 'update_delivery_partner',
                'partner_id' => $otherPartner->id,
                'name' => 'Cross tenant edit',
                'phone' => '01744444444',
                'status' => 'active',
            ])
            ->assertNotFound();
        $this->withHeaders($headers)
            ->postJson('/api/tenant/assistant/delivery/drafts', [
                'action' => 'update_delivery_rate',
                'default_charge' => 1000001,
            ])
            ->assertUnprocessable();
        $this->assertDatabaseHas('delivery_partners', [
            'id' => $otherPartner->id,
            'tenant_id' => $this->otherTenant->id,
        ]);
    }

    public function test_n8n_delivery_intents_are_validated_without_returning_partner_details(): void
    {
        config([
            'services.n8n_assistant.webhook_url' => 'https://n8n.example/webhook/canteen-assistant',
            'services.n8n_assistant.webhook_token' => 'test-webhook-token',
        ]);
        $partner = DeliveryPartner::create([
            'name' => 'Sensitive Courier Name',
            'phone' => '01755555555',
            'status' => 'active',
        ]);
        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'action_draft',
                'message' => 'Choose the partner in the local preview form.',
                'order_draft' => null,
                'report_draft' => null,
                'action_draft' => [
                    'action' => 'create_delivery_partner',
                    'name' => 'Sensitive Courier Name',
                    'phone' => '01755555555',
                ],
            ]),
        ]);

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/tenant/assistant/message', [
                'messages' => [[
                    'role' => 'user',
                    'content' => 'Please add this delivery partner Fresh Courier 01766666666. Contact Sensitive Courier Name at 01755555555.',
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('action_draft.action', 'create_delivery_partner')
            ->assertJsonMissingPath('action_draft.name')
            ->assertJsonMissingPath('action_draft.phone');

        Http::assertSent(function (ClientRequest $request) use ($partner) {
            $payload = $request->data();
            $content = $payload['messages'][0]['content'];

            return !str_contains($content, $partner->name)
                && !str_contains($content, $partner->phone)
                && !str_contains($content, 'Fresh Courier')
                && !str_contains($content, '01766666666')
                && str_contains($content, '[redacted member]')
                && str_contains($content, '[redacted partner details]')
                && str_contains($content, '[redacted phone]');
        });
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
}
