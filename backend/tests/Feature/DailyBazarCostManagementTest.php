<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DailyBazarCostManagementTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Bazar Form Canteen',
            'slug' => 'bazar-form-canteen',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($this->tenant);

        $plan = SubscriptionPlan::create([
            'name' => 'Bazar Form Plan',
            'slug' => 'bazar-form-plan',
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

        $admin = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Bazar Form Admin',
            'username' => 'bazar-form-admin',
            'email' => 'bazar-form-admin@example.test',
            'phone' => '01700000001',
            'token_no' => 123456,
            'role' => 'admin',
            'status' => 'active',
            'password' => Hash::make('correct-password'),
        ]);
        Sanctum::actingAs($admin, ['admin']);
    }

    public function test_admin_can_create_and_edit_a_cost_with_its_selected_date(): void
    {
        $date = now('Asia/Dhaka')->startOfMonth()->addDays(1)->toDateString();
        $updatedDate = now('Asia/Dhaka')->startOfMonth()->addDays(2)->toDateString();

        $response = $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/AddDailyBazarCost', [
                'date' => $date,
                'name' => 'Rice and vegetables',
                'amount' => 1250,
            ])
            ->assertOk();
        $this->assertSame(1, $response->json());

        $costId = DB::table('daily_bazar_costs')
            ->where('tenant_id', $this->tenant->id)
            ->where('date', $date)
            ->value('id');

        $response = $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/EditDailyBazarCost', [
                'cost_id' => $costId,
                'date' => $updatedDate,
                'name' => 'Rice, vegetables and oil',
                'amount' => 1500,
            ])
            ->assertOk();
        $this->assertSame(1, $response->json());

        $this->assertDatabaseHas('daily_bazar_costs', [
            'id' => $costId,
            'tenant_id' => $this->tenant->id,
            'date' => $updatedDate,
            'year' => (int) substr($updatedDate, 0, 4),
            'month' => Carbon::createFromFormat('Y-m-d', $updatedDate)->format('F'),
            'name' => 'Rice, vegetables and oil',
            'amount' => 1500,
        ]);
    }

    public function test_edit_rejects_a_date_already_used_by_another_cost(): void
    {
        $firstDate = now('Asia/Dhaka')->startOfMonth()->addDays(1)->toDateString();
        $occupiedDate = now('Asia/Dhaka')->startOfMonth()->addDays(2)->toDateString();
        $costId = $this->createCost($firstDate, 'Rice', 500);
        $this->createCost($occupiedDate, 'Vegetables', 300);

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/EditDailyBazarCost', [
                'cost_id' => $costId,
                'date' => $occupiedDate,
                'name' => 'Rice',
                'amount' => 600,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date');

        $this->assertDatabaseHas('daily_bazar_costs', [
            'id' => $costId,
            'date' => $firstDate,
            'name' => 'Rice',
            'amount' => 500,
        ]);
    }

    private function createCost(string $date, string $name, float $amount): int
    {
        return DB::table('daily_bazar_costs')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'date' => $date,
            'year' => (int) substr($date, 0, 4),
            'month' => Carbon::createFromFormat('Y-m-d', $date)->format('F'),
            'name' => $name,
            'amount' => $amount,
            'deleted_at' => null,
        ]);
    }
}
