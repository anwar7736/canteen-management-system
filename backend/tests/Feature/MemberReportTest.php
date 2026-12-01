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

class MemberReportTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Member Report Canteen',
            'slug' => 'member-report-canteen',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($this->tenant);
        $plan = SubscriptionPlan::create([
            'name' => 'Member Report Plan',
            'slug' => 'member-report-plan',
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

    public function test_member_reports_only_include_the_authenticated_members_data(): void
    {
        $member = $this->createUser('report-member');
        $otherMember = $this->createUser('other-report-member');
        $date = now('Asia/Dhaka')->subDays(2)->toDateString();

        DB::table('order_meals')->insert([
            $this->orderRow($member, $date, 1, 1, 20, 200),
            $this->orderRow($otherMember, $date, 4, 3, 40, 740),
        ]);
        DB::table('payments')->insert([
            $this->paymentRow($member, $date, 'Complete', 500),
            $this->paymentRow($member, $date, 'Pending', 200),
            $this->paymentRow($otherMember, $date, 'Complete', 9000),
        ]);

        Sanctum::actingAs($member, ['user']);
        $period = [
            'from_date' => now('Asia/Dhaka')->subDays(3)->toDateString(),
            'to_date' => now('Asia/Dhaka')->toDateString(),
        ];

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/user/assistant/report', ['report_type' => 'meal_activity'] + $period)
            ->assertOk()
            ->assertJsonPath('totals.order_count', 1)
            ->assertJsonPath('totals.lunch_quantity', 1)
            ->assertJsonPath('totals.dinner_quantity', 1)
            ->assertJsonPath('totals.order_amount', 200)
            ->assertJsonPath('rows.0.date', $date);

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/user/assistant/report', ['report_type' => 'payment_summary'] + $period)
            ->assertOk()
            ->assertJsonPath('totals.payment_count', 2)
            ->assertJsonPath('totals.settled_payment_count', 1)
            ->assertJsonPath('totals.settled_amount', 500)
            ->assertJsonPath('totals.other_amount', 200);
    }

    public function test_member_report_rejects_unsupported_reports_future_dates_and_ranges_over_one_year(): void
    {
        $member = $this->createUser('report-validation-member');
        Sanctum::actingAs($member, ['user']);
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];
        $today = now('Asia/Dhaka')->toDateString();

        $this->withHeaders($headers)->postJson('/api/user/assistant/report', [
            'report_type' => 'arbitrary_sql',
            'from_date' => $today,
            'to_date' => $today,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('report_type');

        $this->withHeaders($headers)->postJson('/api/user/assistant/report', [
            'report_type' => 'meal_activity',
            'from_date' => $today,
            'to_date' => now('Asia/Dhaka')->addDay()->toDateString(),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('to_date');

        $this->withHeaders($headers)->postJson('/api/user/assistant/report', [
            'report_type' => 'meal_activity',
            'from_date' => now('Asia/Dhaka')->subDays(366)->toDateString(),
            'to_date' => $today,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('from_date');
    }

    private function createUser(string $username): User
    {
        return User::create([
            'tenant_id' => $this->tenant->id,
            'name' => ucfirst($username),
            'username' => $username,
            'email' => $username.'@example.test',
            'phone' => '017'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'token_no' => random_int(111111, 999999),
            'role' => 'user',
            'status' => 'active',
            'password' => Hash::make('correct-password'),
        ]);
    }

    private function orderRow(User $member, string $date, int $lunch, int $dinner, int $charge, int $amount): array
    {
        return [
            'tenant_id' => $this->tenant->id,
            'user_id' => $member->id,
            'token_no' => $member->token_no,
            'lunch' => $lunch,
            'lunch_amount' => 100 * $lunch,
            'dinner' => $dinner,
            'dinner_amount' => 100 * $dinner,
            'total_meal' => $lunch + $dinner,
            'delivery_charge' => $charge,
            'total_amount' => $amount,
            'is_parcel' => 'No',
            'status' => 'Processing',
            'meal_given_date' => $date,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function paymentRow(User $member, string $date, string $status, int $amount): array
    {
        return [
            'tenant_id' => $this->tenant->id,
            'year' => (int) substr($date, 0, 4),
            'month' => \Illuminate\Support\Carbon::parse($date)->format('F'),
            'name' => $member->name,
            'token_no' => (string) $member->token_no,
            'email' => $member->email,
            'phone' => $member->phone,
            'amount' => $amount,
            'address' => 'Private address',
            'transaction_id' => 'REPORT-'.uniqid(),
            'status' => $status,
            'currency' => 'BDT',
            'payment_date' => $date,
            'payment_time' => '12:00:00',
        ];
    }
}
