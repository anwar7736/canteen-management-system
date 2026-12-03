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
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TenantAdminAssistantMealSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Tenant $otherTenant;
    private string $tenantSlug;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant('meal-settings');
        $this->otherTenant = $this->createTenant('other-meal-settings');
        app(TenantContext::class)->set($this->tenant);
        $plan = SubscriptionPlan::create([
            'name' => 'Meal Settings Plan',
            'slug' => 'meal-settings-plan',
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
        Sanctum::actingAs($this->createUser($this->tenant), ['admin']);
        $this->tenantSlug = $this->tenant->slug;
    }

    public function test_meal_menu_update_is_previewed_tenant_scoped_and_confirmed_once(): void
    {
        $menuId = $this->createMenu($this->tenant, 'Monday', 'Rice', 'Fish');
        $otherMenuId = $this->createMenu($this->otherTenant, 'Monday', 'Bread', 'Egg');
        $draft = $this->draft([
            'action' => 'update_meal_menu',
            'day' => 'monday',
            'lunch_item' => 'Rice and lentils',
            'dinner_item' => 'Fish curry',
        ])->assertCreated()
            ->assertJsonPath('action', 'update_meal_menu')
            ->assertJsonPath('day', 'Monday')
            ->assertJsonPath('previous.lunch_item', 'Rice')
            ->assertJsonPath('next.dinner_item', 'Fish curry');
        $draftId = $draft->json('draft_id');

        $this->assertDatabaseHas('daily_meal_items', [
            'id' => $menuId,
            'lunch_item' => 'Rice',
            'dinner_item' => 'Fish',
        ]);
        $this->confirm($draftId)->assertOk()->assertJsonPath('message', 'Meal menu updated.');
        $this->assertDatabaseHas('daily_meal_items', [
            'id' => $menuId,
            'tenant_id' => $this->tenant->id,
            'lunch_item' => 'Rice and lentils',
            'dinner_item' => 'Fish curry',
        ]);
        $this->assertDatabaseHas('daily_meal_items', [
            'id' => $otherMenuId,
            'tenant_id' => $this->otherTenant->id,
            'lunch_item' => 'Bread',
            'dinner_item' => 'Egg',
        ]);
        $this->confirm($draftId)->assertStatus(409);
    }

    public function test_partial_meal_rate_update_preserves_other_settings_and_stale_preview_is_rejected(): void
    {
        $rateId = $this->createMealRate($this->tenant, 40, 50, '12:00', '18:00');
        $otherRateId = $this->createMealRate($this->otherTenant, 25, 30, '11:00', '17:00');
        $draft = $this->draft([
            'action' => 'update_meal_rate',
            'lunch_rate' => 60,
        ])->assertCreated()
            ->assertJsonPath('previous.lunch_rate', 40)
            ->assertJsonPath('next.lunch_rate', 60)
            ->assertJsonPath('next.lunch_rate_bangla', '৬০')
            ->assertJsonPath('next.dinner_rate', 50)
            ->assertJsonPath('next.total_rate', 110)
            ->assertJsonPath('next.lunch_expiry_time', '12:00');

        DB::table('meal_rates')->where('id', $rateId)->update(['dinner_rate' => 55, 'total_rate' => 95]);
        $this->confirm($draft->json('draft_id'))->assertStatus(409);
        $this->assertDatabaseHas('meal_rates', [
            'id' => $rateId,
            'lunch_rate' => 40,
            'dinner_rate' => 55,
            'total_rate' => 95,
        ]);
        $this->assertDatabaseHas('meal_rates', [
            'id' => $otherRateId,
            'tenant_id' => $this->otherTenant->id,
            'lunch_rate' => 25,
            'dinner_rate' => 30,
        ]);
    }

    public function test_meal_settings_reject_unknown_menu_days_and_invalid_rate_deadlines(): void
    {
        $this->createMenu($this->otherTenant, 'Monday', 'Bread', 'Egg');

        $this->draft([
            'action' => 'update_meal_menu',
            'day' => 'Monday',
            'lunch_item' => 'Rice',
            'dinner_item' => 'Fish',
        ])->assertUnprocessable();
        $this->draft([
            'action' => 'update_meal_rate',
            'lunch_expiry_time' => '99:99',
        ])->assertUnprocessable();

        $this->assertSame(0, DB::table('assistant_action_audits')->count());
    }

    public function test_tenant_assistant_accepts_a_valid_meal_menu_action_from_n8n(): void
    {
        config([
            'services.n8n_assistant.webhook_url' => 'https://n8n.example/webhook/canteen-assistant',
            'services.n8n_assistant.webhook_token' => 'test-webhook-token',
        ]);
        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'action_draft',
                'message' => 'Review the menu update before saving it.',
                'order_draft' => null,
                'report_draft' => null,
                'action_draft' => [
                    'action' => 'update_meal_menu',
                    'day' => 'Monday',
                    'lunch_item' => 'Rice',
                    'dinner_item' => 'Fish',
                ],
            ]),
        ]);

        $this->withHeader('X-Tenant-Slug', $this->tenantSlug)
            ->postJson('/api/tenant/assistant/message', [
                'messages' => [['role' => 'user', 'content' => 'Update Monday meal menu.']],
            ])
            ->assertOk()
            ->assertJsonPath('type', 'action_draft')
            ->assertJsonPath('action_draft.action', 'update_meal_menu')
            ->assertJsonPath('action_draft.day', 'Monday');
    }

    // Gemini's schema makes it send every field, with null for those that are not changing
    public function test_tenant_assistant_accepts_a_partial_meal_rate_draft_with_empty_fields(): void
    {
        config([
            'services.n8n_assistant.webhook_url' => 'https://n8n.example/webhook/canteen-assistant',
            'services.n8n_assistant.webhook_token' => 'test-webhook-token',
        ]);
        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'action_draft',
                'message' => 'Review the lunch rate before saving it.',
                'order_draft' => null,
                'report_draft' => null,
                'action_draft' => [
                    'action' => 'update_meal_rate',
                    'title' => null,
                    'status' => null,
                    'lunch_rate' => 100,
                    'dinner_rate' => null,
                    'lunch_expiry_time' => null,
                    'dinner_expiry_time' => '',
                ],
            ]),
        ]);

        $this->withHeader('X-Tenant-Slug', $this->tenantSlug)
            ->postJson('/api/tenant/assistant/message', [
                'messages' => [['role' => 'user', 'content' => 'Dupurer meal rate 100tk kore dao']],
            ])
            ->assertOk()
            ->assertJsonPath('action_draft.action', 'update_meal_rate')
            ->assertJsonPath('action_draft.lunch_rate', 100)
            ->assertJsonMissingPath('action_draft.dinner_rate');
    }

    private function draft(array $payload)
    {
        return $this->withHeader('X-Tenant-Slug', $this->tenantSlug)
            ->postJson('/api/tenant/assistant/meal-settings/drafts', $payload);
    }

    private function confirm(string $draftId)
    {
        return $this->withHeader('X-Tenant-Slug', $this->tenantSlug)
            ->postJson("/api/tenant/assistant/meal-settings/drafts/{$draftId}/confirm");
    }

    private function createTenant(string $slug): Tenant
    {
        return Tenant::create([
            'name' => ucfirst(str_replace('-', ' ', $slug)),
            'slug' => $slug,
            'status' => 'active',
        ]);
    }

    private function createUser(Tenant $tenant): User
    {
        return User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Meal Settings Admin',
            'username' => 'meal-settings-admin',
            'email' => 'meal-settings-admin@example.test',
            'phone' => '01700000000',
            'token_no' => 987654,
            'role' => 'admin',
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

    private function createMealRate(
        Tenant $tenant,
        int $lunchRate,
        int $dinnerRate,
        string $lunchDeadline,
        string $dinnerDeadline
    ): int {
        return DB::table('meal_rates')->insertGetId([
            'tenant_id' => $tenant->id,
            'lunch_rate' => $lunchRate,
            'lunch_rate_bangla' => $this->toBanglaDigits($lunchRate),
            'dinner_rate' => $dinnerRate,
            'dinner_rate_bangla' => $this->toBanglaDigits($dinnerRate),
            'total_rate' => $lunchRate + $dinnerRate,
            'lunch_expiry_time' => $lunchDeadline,
            'dinner_expiry_time' => $dinnerDeadline,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function toBanglaDigits(int $value): string
    {
        return strtr((string) $value, [
            '0' => '০',
            '1' => '১',
            '2' => '২',
            '3' => '৩',
            '4' => '৪',
            '5' => '৫',
            '6' => '৬',
            '7' => '৭',
            '8' => '৮',
            '9' => '৯',
        ]);
    }
}
