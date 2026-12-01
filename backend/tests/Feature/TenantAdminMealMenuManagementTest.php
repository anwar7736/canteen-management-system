<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TenantAdminMealMenuManagementTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Tenant $otherTenant;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant('meal-menu-admin');
        $this->otherTenant = $this->createTenant('meal-menu-other');
        app(TenantContext::class)->set($this->tenant);
        $plan = SubscriptionPlan::create([
            'name' => 'Meal Menu Plan',
            'slug' => 'meal-menu-plan',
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
        $this->admin = $this->createUser($this->tenant, 'admin', 'meal-menu-admin');
        Sanctum::actingAs($this->admin, ['admin']);
    }

    public function test_tenant_admin_can_create_update_and_delete_weekday_menus(): void
    {
        $menuId = $this->createMenu($this->tenant, 'শনিবার', 'ভাত', 'মাছ');
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];

        $this->withHeaders($headers)
            ->getJson('/api/tenant/meal-menus')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.day', 'শনিবার');

        $created = $this->withHeaders($headers)
            ->postJson('/api/tenant/meal-menus', [
                'day' => 'রবিবার',
                'lunch_item' => 'ভাত, ডাল',
                'dinner_item' => 'মাছ, সবজি',
            ])
            ->assertCreated()
            ->assertJsonPath('day', 'রবিবার');
        $createdId = $created->json('id');

        $this->withHeaders($headers)
            ->putJson("/api/tenant/meal-menus/{$menuId}", [
                'day' => 'শনিবার',
                'lunch_item' => 'মুরগি, সবজি',
                'dinner_item' => 'বড় মাছ',
            ])
            ->assertOk()
            ->assertJsonPath('lunch_item', 'মুরগি, সবজি');

        $this->withHeaders($headers)
            ->postJson('/api/tenant/meal-menus', [
                'day' => 'শনিবার',
                'lunch_item' => 'duplicate',
                'dinner_item' => 'duplicate',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('day');

        $this->withHeaders($headers)
            ->deleteJson("/api/tenant/meal-menus/{$createdId}")
            ->assertNoContent();

        $this->assertDatabaseHas('daily_meal_items', [
            'id' => $menuId,
            'tenant_id' => $this->tenant->id,
            'lunch_item' => 'মুরগি, সবজি',
            'dinner_item' => 'বড় মাছ',
        ]);
        $this->assertDatabaseMissing('daily_meal_items', ['id' => $createdId]);
    }

    public function test_meal_menu_crud_is_tenant_scoped_and_admin_only(): void
    {
        $otherMenuId = $this->createMenu($this->otherTenant, 'সোমবার', 'ভাত', 'ডিম');
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];

        $this->withHeaders($headers)
            ->getJson('/api/tenant/meal-menus')
            ->assertOk()
            ->assertJsonCount(0);
        $this->withHeaders($headers)
            ->putJson("/api/tenant/meal-menus/{$otherMenuId}", [
                'day' => 'সোমবার',
                'lunch_item' => 'বিদেশি',
                'dinner_item' => 'বিদেশি',
            ])
            ->assertNotFound();
        $this->withHeaders($headers)
            ->deleteJson("/api/tenant/meal-menus/{$otherMenuId}")
            ->assertNotFound();
        $this->assertDatabaseHas('daily_meal_items', [
            'id' => $otherMenuId,
            'tenant_id' => $this->otherTenant->id,
        ]);

        Sanctum::actingAs($this->createUser($this->tenant, 'user', 'meal-menu-member'), ['user']);
        $this->withHeaders($headers)
            ->postJson('/api/tenant/meal-menus', [
                'day' => 'মঙ্গলবার',
                'lunch_item' => 'ভাত',
                'dinner_item' => 'মাছ',
            ])
            ->assertForbidden();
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

    private function createMenu(Tenant $tenant, string $day, string $lunch, string $dinner): int
    {
        return DB::table('daily_meal_items')->insertGetId([
            'tenant_id' => $tenant->id,
            'day' => $day,
            'lunch_item' => $lunch,
            'dinner_item' => $dinner,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
