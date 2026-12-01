<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantFaq;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TenantFaqTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'FAQ Test Canteen',
            'slug' => 'faq-test-canteen',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($this->tenant);
        $this->activateSubscription($this->tenant);
    }

    public function test_tenant_admin_can_manage_faqs_and_cannot_publish_more_than_thirty(): void
    {
        $admin = $this->createUser('admin', 'faq-admin');
        Sanctum::actingAs($admin, ['admin']);

        $created = $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/tenant/faqs', [
                'question' => 'How do I order a meal?',
                'answer' => 'Choose a future meal date and confirm the draft.',
                'is_active' => true,
                'sort_order' => 2,
            ])
            ->assertCreated()
            ->assertJsonPath('is_active', true);
        $faqId = $created->json('id');

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->getJson('/api/tenant/faqs')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.question', 'How do I order a meal?');

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->putJson('/api/tenant/faqs/'.$faqId, [
                'question' => 'How can I order a meal?',
                'answer' => 'Review the date and quantities before confirming.',
                'is_active' => false,
                'sort_order' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('is_active', false);

        for ($index = 0; $index < 30; $index++) {
            TenantFaq::create([
                'question' => 'Published question '.$index,
                'answer' => 'Approved answer '.$index,
                'is_active' => true,
            ]);
        }

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/tenant/faqs', [
                'question' => 'One more published question',
                'answer' => 'This should exceed the tenant limit.',
                'is_active' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_active');

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->deleteJson('/api/tenant/faqs/'.$faqId)
            ->assertNoContent();
    }

    public function test_member_assistant_receives_only_published_faqs_from_its_own_tenant(): void
    {
        TenantFaq::create([
            'question' => 'How do I see my meal order?',
            'answer' => 'Open Meal orders in your member panel.',
            'is_active' => true,
        ]);
        TenantFaq::create([
            'question' => 'Draft question',
            'answer' => 'This must not be sent to the assistant.',
            'is_active' => false,
        ]);

        $otherTenant = Tenant::create([
            'name' => 'Other FAQ Canteen',
            'slug' => 'other-faq-canteen',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($otherTenant);
        TenantFaq::create([
            'question' => 'Other canteen secret',
            'answer' => 'This answer must stay in the other tenant.',
            'is_active' => true,
        ]);
        app(TenantContext::class)->set($this->tenant);

        $member = $this->createUser('user', 'faq-member');
        Sanctum::actingAs($member, ['user']);
        config([
            'services.n8n_assistant.webhook_url' => 'https://n8n.example/webhook/canteen-assistant',
            'services.n8n_assistant.webhook_token' => 'test-webhook-token',
        ]);
        Http::fake([
            'https://n8n.example/webhook/canteen-assistant' => Http::response([
                'type' => 'faq',
                'message' => 'Open Meal orders in your member panel.',
                'order_draft' => null,
            ]),
        ]);

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/user/assistant/message', [
                'messages' => [['role' => 'user', 'content' => 'Where can I see my order?']],
            ])
            ->assertOk()
            ->assertJsonPath('type', 'faq');

        Http::assertSent(function (ClientRequest $request) {
            $faqEntries = $request->data()['context']['faq_entries'] ?? [];

            return $faqEntries === [[
                'question' => 'How do I see my meal order?',
                'answer' => 'Open Meal orders in your member panel.',
            ]];
        });
    }

    public function test_members_cannot_manage_tenant_faqs(): void
    {
        $member = $this->createUser('user', 'faq-forbidden-member');
        Sanctum::actingAs($member, ['user']);

        $this->withHeader('X-Tenant-Slug', $this->tenant->slug)
            ->postJson('/api/tenant/faqs', [
                'question' => 'Unauthorized FAQ',
                'answer' => 'Member must not create this.',
            ])
            ->assertForbidden();
    }

    private function activateSubscription(Tenant $tenant): void
    {
        $plan = SubscriptionPlan::create([
            'name' => 'FAQ Test Plan '.$tenant->slug,
            'slug' => 'faq-test-plan-'.$tenant->slug,
            'price' => 100,
            'currency' => 'BDT',
            'interval' => 'monthly',
            'trial_days' => 0,
            'active' => true,
        ]);

        TenantSubscription::create([
            'tenant_id' => $tenant->id,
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
