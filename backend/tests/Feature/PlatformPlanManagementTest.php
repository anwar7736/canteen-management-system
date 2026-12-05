<?php

namespace Tests\Feature;

use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformPlanManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $platformAdmin = User::withoutGlobalScopes()->forceCreate([
            'tenant_id' => null,
            'name' => 'Plans Platform Admin',
            'username' => 'plans-platform-admin',
            'email' => 'plans-platform-admin@example.test',
            'phone' => '01700000041',
            'token_no' => 999041,
            'role' => 'platform_admin',
            'status' => 'active',
            'password' => 'correct-password',
        ]);
        Sanctum::actingAs($platformAdmin, ['platform_admin']);
    }

    public function test_platform_admin_can_create_update_deactivate_and_delete_plans(): void
    {
        $created = $this->postJson('/api/platform/plans', [
            'name' => 'Growth Plan',
            'price' => 1200,
            'currency' => 'BDT',
            'interval' => 'monthly',
            'trial_days' => 14,
            'max_members' => 250,
            'features' => ['member_management', 'reports'],
            'active' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('name', 'Growth Plan')
            ->assertJsonPath('slug', 'growth-plan')
            ->assertJsonPath('active', true)
            ->assertJsonPath('max_members', 250);
        $planId = $created->json('id');

        $this->postJson('/api/platform/plans', [
            'name' => 'Growth Plan',
            'price' => 1200,
            'currency' => 'BDT',
            'interval' => 'monthly',
            'trial_days' => 14,
            'max_members' => 250,
            'features' => ['member_management', 'reports'],
            'active' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('slug', 'growth-plan-2');

        $this->putJson("/api/platform/plans/{$planId}", [
            'name' => 'Growth Plus',
            'price' => 1500,
            'currency' => 'BDT',
            'interval' => 'yearly',
            'trial_days' => 7,
            'max_members' => null,
            'features' => ['member_management', 'meal_orders', 'reports'],
            'active' => false,
        ])
            ->assertOk()
            ->assertJsonPath('name', 'Growth Plus')
            ->assertJsonPath('interval', 'yearly')
            ->assertJsonPath('active', false);

        $this->assertDatabaseHas('subscription_plans', [
            'id' => $planId,
            'slug' => 'growth-plus',
            'active' => false,
        ]);

        $this->deleteJson("/api/platform/plans/{$planId}")
            ->assertOk()
            ->assertJsonPath('message', 'Subscription plan deleted.');
        $this->assertDatabaseMissing('subscription_plans', ['id' => $planId]);
    }

    public function test_plan_linked_to_subscription_or_payment_history_cannot_be_deleted(): void
    {
        $tenant = Tenant::create([
            'name' => 'Plan History Canteen',
            'slug' => 'plan-history-canteen',
            'status' => 'active',
        ]);
        $plan = SubscriptionPlan::create([
            'name' => 'Historical Plan',
            'slug' => 'historical-plan',
            'price' => 900,
            'currency' => 'BDT',
            'interval' => 'monthly',
            'trial_days' => 0,
            'active' => false,
        ]);
        $subscription = TenantSubscription::create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => 'active',
        ]);
        SubscriptionPayment::create([
            'tenant_id' => $tenant->id,
            'subscription_id' => $subscription->id,
            'plan_id' => $plan->id,
            'amount' => 900,
            'currency' => 'BDT',
            'transaction_id' => 'plan-delete-history',
            'status' => 'Complete',
            'gateway' => 'sslcommerz',
        ]);

        $this->deleteJson("/api/platform/plans/{$plan->id}")
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'This plan is linked to subscription or payment history. Deactivate it instead.'
            );
        $this->assertDatabaseHas('subscription_plans', ['id' => $plan->id]);
    }
}
