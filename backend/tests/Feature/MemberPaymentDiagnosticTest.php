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

class MemberPaymentDiagnosticTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Payment Diagnostic Canteen',
            'slug' => 'payment-diagnostic-canteen',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($this->tenant);
        $plan = SubscriptionPlan::create([
            'name' => 'Payment Diagnostic Plan',
            'slug' => 'payment-diagnostic-plan',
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

    public function test_member_can_get_read_only_diagnostics_for_owned_payments_only(): void
    {
        $member = $this->createUser('diagnostic-member');
        $otherMember = $this->createUser('other-diagnostic-member');
        $paymentId = $this->createPayment($member, 'Pending', 500);
        $otherPaymentId = $this->createPayment($otherMember, 'Complete', 9000);
        Sanctum::actingAs($member, ['user']);
        $headers = ['X-Tenant-Slug' => $this->tenant->slug];

        $this->withHeaders($headers)
            ->getJson('/api/user/assistant/payments')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $paymentId)
            ->assertJsonMissingPath('0.transaction_id')
            ->assertJsonMissingPath('0.email')
            ->assertJsonMissingPath('0.phone');

        $this->withHeaders($headers)
            ->postJson('/api/user/assistant/payment-diagnose', [
                'payment_id' => $paymentId,
                'issue_type' => 'failed_but_debited',
            ])
            ->assertOk()
            ->assertJsonPath('payment.status', 'Pending')
            ->assertJsonPath('payment.amount', 500)
            ->assertJsonPath('support_path', '/send_message')
            ->assertJsonPath('guidance', 'The payment has not been confirmed as settled yet. Check again later. If your bank account was charged, do not retry the payment; contact your canteen administrator.');

        $this->assertSame(
            'Pending',
            DB::table('payments')->where('id', $paymentId)->value('status')
        );

        $this->withHeaders($headers)
            ->postJson('/api/user/assistant/payment-diagnose', [
                'payment_id' => $otherPaymentId,
                'issue_type' => 'other',
            ])
            ->assertForbidden();
    }

    public function test_payment_diagnosis_rejects_unknown_issue_types(): void
    {
        $member = $this->createUser('diagnostic-validation-member');
        $paymentId = $this->createPayment($member, 'Failed', 300);
        Sanctum::actingAs($member, ['user']);

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/user/assistant/payment-diagnose', [
                'payment_id' => $paymentId,
                'issue_type' => 'change_payment_status',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('issue_type');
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

    private function createPayment(User $member, string $status, int $amount): int
    {
        return DB::table('payments')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'year' => now('Asia/Dhaka')->year,
            'month' => now('Asia/Dhaka')->format('F'),
            'name' => $member->name,
            'token_no' => (string) $member->token_no,
            'email' => $member->email,
            'phone' => $member->phone,
            'amount' => $amount,
            'address' => 'Private address',
            'transaction_id' => 'DIAGNOSTIC-'.uniqid(),
            'status' => $status,
            'currency' => 'BDT',
            'payment_date' => now('Asia/Dhaka')->toDateString(),
            'payment_time' => '12:00:00',
        ]);
    }
}
