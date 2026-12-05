<?php

namespace Tests\Feature;

use App\Models\OTPModel;
use App\Models\MonthlyStatement;
use App\Models\DeliveryPartner;
use App\Events\TenantDataChanged;
use App\Events\UserAccessRevoked;
use App\Models\MemberSignupVerification;
use App\Models\Tenant;
use App\Models\TenantSignupVerification;
use App\Models\TenantSubscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\MealRate;
use App\Models\TenantDeliverySetting;
use App\Models\User;
use App\Http\Controllers\OrderMealController;
use App\Services\BrowserPushNotificationService;
use App\Services\PusherConfiguration;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification as LaravelNotification;
use Laravel\Sanctum\Sanctum;
use App\Mail\VerificationMail;
use App\Mail\TenantSignupVerificationMail;
use App\Mail\MemberSignupVerificationMail;
use Tests\TestCase;

class ApiAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_routes_require_a_valid_user_or_admin_token(): void
    {
        $this->getJson('/api/all_members')->assertUnauthorized();

        $user = $this->createUser('user');
        $token = $user->createToken('test', ['user'])->plainTextToken;

        $this->withToken($token)->getJson('/api/all_members')->assertForbidden();
    }

    public function test_inactive_tenant_member_is_blocked_even_with_a_valid_token(): void
    {
        $tenant = Tenant::create([
            'name' => 'Inactive Member Canteen',
            'slug' => 'inactive-member-canteen',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($tenant);
        $member = $this->createUser('user', 'inactive-member');
        $member->status = 'inactive';
        $member->save();
        $token = $member->createToken('inactive-member-test', ['user'])->plainTextToken;

        $this->withToken($token)
            ->withHeader('X-Tenant-Slug', $tenant->slug)
            ->getJson('/api/user')
            ->assertForbidden()
            ->assertJsonPath('message', 'Your account is inactive.');
    }

    public function test_tenant_admin_suspending_a_member_revokes_tokens_and_broadcasts_access_revocation(): void
    {
        Event::fake([TenantDataChanged::class, UserAccessRevoked::class]);
        $pusherConfiguration = \Mockery::mock(PusherConfiguration::class);
        $pusherConfiguration->shouldReceive('apply')->andReturn(true);
        $this->app->instance(PusherConfiguration::class, $pusherConfiguration);

        $tenant = Tenant::query()->firstOrFail();
        app(TenantContext::class)->set($tenant);
        $admin = $this->createUser('admin', 'member-suspension-admin');
        $member = $this->createUser('user', 'member-suspension-member');
        $memberToken = $member->createToken('member-suspension-test')->accessToken;
        $adminToken = $admin->createToken('member-suspension-admin', ['admin'])->plainTextToken;

        $this->withToken($adminToken)
            ->withHeader('X-Tenant-Slug', $tenant->slug)
            ->postJson('/api/edit_member', [
                'id' => $member->id,
                'name' => $member->name,
                'username' => $member->username,
                'email' => $member->email,
                'phone' => (string) $member->phone,
                'role' => 'user',
                'status' => 'inactive',
                'token_no' => $member->token_no,
                'address' => $member->address,
            ])
            ->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $memberToken->id]);
        Event::assertDispatched(
            UserAccessRevoked::class,
            fn (UserAccessRevoked $event) => $event->userId === (int) $member->id && $event->reason === 'suspended'
        );
        Event::assertDispatched(TenantDataChanged::class, fn (TenantDataChanged $event) => $event->tenantSlug === $tenant->slug);
    }

    public function test_notification_details_are_available_to_the_author_and_recipient_only(): void
    {
        $tenant = Tenant::create([
            'name' => 'Notification Details Canteen',
            'slug' => 'notification-details-canteen',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($tenant);

        $author = $this->createUser('admin', 'notification-author');
        $recipient = $this->createUser('user', 'notification-recipient');
        $otherUser = $this->createUser('user', 'notification-other');
        $notificationId = DB::table('notifications')->insertGetId([
            'tenant_id' => $tenant->id,
            'author_id' => $author->id,
            'author_name' => $author->name,
            'msg_title' => 'Service update',
            'msg_body' => '<p>Kitchen closes early.</p>',
            'create_date' => '2026-11-29',
            'create_time' => '12:00:00',
        ]);
        DB::table('notification_details')->insert([
            'tenant_id' => $tenant->id,
            'notification_id' => $notificationId,
            'user_id' => $recipient->id,
            'status' => 'Unread',
            'create_date' => '2026-11-29',
            'create_time' => '12:00:00',
        ]);

        foreach ([$author, $recipient] as $user) {
            Sanctum::actingAs($user, [$user->role]);
            $this->withHeader('X-Tenant-Slug', $tenant->slug)
                ->getJson('/api/GetNotificationDetail/'.$notificationId)
                ->assertOk()
                ->assertJsonPath('notification_id', $notificationId)
                ->assertJsonPath('msg_body', '<p>Kitchen closes early.</p>');
        }

        Sanctum::actingAs($otherUser, ['user']);
        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->getJson('/api/GetNotificationDetail/'.$notificationId)
            ->assertForbidden();

        Sanctum::actingAs($author, ['admin']);
        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->getJson('/api/GetSelfCreatedNotification/'.$author->id)
            ->assertOk()
            ->assertJsonPath('0.notification_id', $notificationId);
    }

    public function test_admin_notification_history_filters_by_date_range(): void
    {
        $tenant = Tenant::create([
            'name' => 'Notification History Canteen',
            'slug' => 'notification-history-canteen',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($tenant);
        $author = $this->createUser('admin', 'notification-history-author');
        $plan = SubscriptionPlan::create([
            'name' => 'Notification History Plan',
            'slug' => 'notification-history-plan',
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
        $baseNotification = [
            'tenant_id' => $tenant->id,
            'author_id' => $author->id,
            'author_name' => $author->name,
            'msg_body' => '<p>Kitchen update.</p>',
            'create_time' => '12:00:00',
        ];
        DB::table('notifications')->insert([
            ...$baseNotification,
            'msg_title' => 'In range',
            'create_date' => '2026-12-01',
        ]);
        DB::table('notifications')->insert([
            ...$baseNotification,
            'msg_title' => 'Outside range',
            'create_date' => '2026-11-30',
        ]);
        $token = $author->createToken('notification-history-test', ['admin'])->plainTextToken;

        $this->withToken($token)
            ->withHeader('X-Tenant-Slug', $tenant->slug)
            ->getJson('/api/GetAllNotificationForAdmin/'.$author->id.'?from_date=2026-12-01&to_date=2026-12-31')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.msg_title', 'In range');

        $this->withToken($token)
            ->withHeader('X-Tenant-Slug', $tenant->slug)
            ->getJson('/api/GetAllNotificationForAdmin/'.$author->id.'?from_date=2026-12-31&to_date=2026-12-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to_date');
    }

    public function test_member_messages_are_added_to_the_tenant_admin_inbox(): void
    {
        $tenant = Tenant::create([
            'name' => 'Member Message Canteen',
            'slug' => 'member-message-canteen',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($tenant);
        $admin = $this->createUser('admin', 'member-message-admin');
        $member = $this->createUser('user', 'member-message-user');
        $memberToken = $member->createToken('member-message-test', ['user'])->plainTextToken;
        $adminToken = $admin->createToken('member-message-admin-test', ['admin'])->plainTextToken;

        $this->withToken($memberToken)
            ->withHeader('X-Tenant-Slug', $tenant->slug)
            ->postJson('/api/SendMessage', [
                'msg_title' => 'Meal question',
                'msg_body' => 'Could you confirm the menu?',
            ])
            ->assertOk();

        $notification = DB::table('notifications')
            ->where('tenant_id', $tenant->id)
            ->where('author_id', $member->id)
            ->first();
        $this->assertNotNull($notification);
        $this->assertDatabaseHas('notification_details', [
            'tenant_id' => $tenant->id,
            'notification_id' => $notification->id,
            'user_id' => $admin->id,
            'status' => 'Latest',
        ]);

        Sanctum::actingAs($admin, ['admin']);
        $adminInboxResponse = $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->getJson('/api/GetAdminNotificationByUser/'.$admin->id);
        $this->assertSame(200, $adminInboxResponse->status(), $adminInboxResponse->getContent());
        $adminInboxResponse
            ->assertJsonPath('0.msg_title', 'Meal question');
    }

    public function test_admin_can_remove_only_its_own_notification_inbox_entry(): void
    {
        $tenant = Tenant::create([
            'name' => 'Notification Inbox Canteen',
            'slug' => 'notification-inbox-canteen',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($tenant);
        $admin = $this->createUser('admin', 'notification-inbox-admin');
        $otherAdmin = $this->createUser('admin', 'notification-inbox-other-admin');
        $member = $this->createUser('user', 'notification-inbox-member');
        $plan = SubscriptionPlan::create([
            'name' => 'Notification Inbox Plan',
            'slug' => 'notification-inbox-plan',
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
        $notificationId = DB::table('notifications')->insertGetId([
            'tenant_id' => $tenant->id,
            'author_id' => $member->id,
            'author_name' => $member->name,
            'msg_title' => 'Meal question',
            'msg_body' => 'Can I change my order?',
            'create_date' => '2026-12-05',
            'create_time' => '12:00:00',
        ]);
        foreach ([$admin, $otherAdmin] as $recipient) {
            DB::table('notification_details')->insert([
                'tenant_id' => $tenant->id,
                'notification_id' => $notificationId,
                'user_id' => $recipient->id,
                'status' => 'Unread',
                'create_date' => '2026-12-05',
                'create_time' => '12:00:00',
            ]);
        }
        $token = $admin->createToken('notification-inbox-admin-test', ['admin'])->plainTextToken;

        $this->withToken($token)
            ->withHeader('X-Tenant-Slug', $tenant->slug)
            ->deleteJson('/api/tenant/notifications/inbox/'.$notificationId)
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $this->assertDatabaseMissing('notification_details', [
            'tenant_id' => $tenant->id,
            'notification_id' => $notificationId,
            'user_id' => $admin->id,
        ]);
        $this->assertDatabaseHas('notification_details', [
            'tenant_id' => $tenant->id,
            'notification_id' => $notificationId,
            'user_id' => $otherAdmin->id,
        ]);
        $this->assertDatabaseHas('notifications', ['id' => $notificationId]);

        $this->withToken($token)
            ->withHeader('X-Tenant-Slug', $tenant->slug)
            ->deleteJson('/api/tenant/notifications/inbox/'.$notificationId)
            ->assertNotFound();
    }

    public function test_admin_email_notifications_are_available_in_the_member_inbox(): void
    {
        $tenant = Tenant::create([
            'name' => 'Email Notification Canteen',
            'slug' => 'email-notification-canteen',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($tenant);
        $admin = $this->createUser('admin', 'email-notification-admin');
        $member = $this->createUser('user', 'email-notification-member');
        $plan = SubscriptionPlan::create([
            'name' => 'Email Notification Plan',
            'slug' => 'email-notification-plan',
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
        LaravelNotification::fake();
        $adminToken = $admin->createToken('email-notification-admin-test', ['admin'])->plainTextToken;

        $this->withToken($adminToken)
            ->withHeader('X-Tenant-Slug', $tenant->slug)
            ->postJson('/api/SendEmailNotification', [
                'receivers' => 'ForAllUser',
                'msg_title' => 'Kitchen update',
                'msg_body' => 'The kitchen will close early today.',
            ])
            ->assertOk()
            ->assertContent('1');

        $notification = DB::table('notifications')->sole();
        $this->assertSame($admin->id, (int) $notification->author_id);
        $this->assertSame('Kitchen update', $notification->msg_title);
        $this->assertDatabaseHas('notification_details', [
            'tenant_id' => $tenant->id,
            'notification_id' => $notification->id,
            'user_id' => $member->id,
            'status' => 'Latest',
        ]);

        Sanctum::actingAs($member, ['user']);
        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->getJson('/api/GetAdminNotificationByUser/'.$member->id)
            ->assertOk()
            ->assertJsonPath('0.notification_id', $notification->id)
            ->assertJsonPath('0.msg_title', 'Kitchen update');
    }

    public function test_tenant_admin_and_platform_admin_can_reply_in_a_scoped_support_thread(): void
    {
        $tenant = Tenant::create([
            'name' => 'Support Thread Canteen',
            'slug' => 'support-thread-canteen',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($tenant);
        $admin = $this->createUser('admin', 'support-thread-admin');
        $platformAdmin = $this->createPlatformAdmin();
        $pushNotifications = \Mockery::mock(BrowserPushNotificationService::class);
        $pushNotifications->shouldReceive('sendToUsers')
            ->times(3)
            ->withArgs(function ($recipients, array $payload) use ($tenant, $admin, $platformAdmin) {
                $recipientIds = collect($recipients)->pluck('id')->map(fn ($id) => (int) $id)->all();
                if ($payload['url'] === '/platform/support') {
                    return in_array($platformAdmin->id, $recipientIds, true);
                }

                return $payload['url'] === '/t/'.$tenant->slug.'/admin/support'
                    && in_array($admin->id, $recipientIds, true);
            });
        $this->app->instance(BrowserPushNotificationService::class, $pushNotifications);
        $adminToken = $admin->createToken('support-thread-admin-test', ['admin'])->plainTextToken;
        $createResponse = $this->withToken($adminToken)
            ->withHeader('X-Tenant-Slug', $tenant->slug)
            ->postJson('/api/tenant/support/conversations', [
                'subject' => 'Payment callback issue',
                'body' => 'A payment remains pending after checkout.',
            ])
            ->assertCreated();
        $conversationId = $createResponse->json('id');
        $this->assertNotEmpty($conversationId);
        $this->withToken($adminToken)
            ->withHeader('X-Tenant-Slug', $tenant->slug)
            ->getJson('/api/tenant/support/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.latest_message.body', 'A payment remains pending after checkout.');

        Sanctum::actingAs($platformAdmin, ['platform_admin']);
        $platformInboxResponse = $this
            ->getJson('/api/platform/support/conversations');
        $this->assertSame(200, $platformInboxResponse->status(), $platformInboxResponse->getContent());
        $platformInboxResponse
            ->assertJsonPath('data.0.tenant.slug', $tenant->slug)
            ->assertJsonPath('data.0.subject', 'Payment callback issue')
            ->assertJsonPath('data.0.latest_message.body', 'A payment remains pending after checkout.');
        $this
            ->postJson('/api/platform/support/conversations/'.$conversationId.'/messages', [
                'body' => 'We are checking the payment gateway callback.',
            ])
            ->assertOk()
            ->assertJsonPath('messages.1.author_role', 'platform_admin');

        Sanctum::actingAs($admin, ['admin']);
        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->getJson('/api/tenant/support/conversations/'.$conversationId)
            ->assertOk()
            ->assertJsonPath('messages.1.body', 'We are checking the payment gateway callback.');
        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->postJson('/api/tenant/support/conversations/'.$conversationId.'/messages', [
                'body' => 'The tenant admin has added more details.',
            ])
            ->assertOk()
            ->assertJsonPath('messages.2.author_role', 'admin');
        $otherTenant = Tenant::create([
            'name' => 'Other Support Canteen',
            'slug' => 'other-support-canteen',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($otherTenant);
        $otherAdmin = $this->createUser('admin', 'other-support-admin');
        Sanctum::actingAs($otherAdmin, ['admin']);
        $this->withHeader('X-Tenant-Slug', $otherTenant->slug)
            ->getJson('/api/tenant/support/conversations/'.$conversationId)
            ->assertNotFound();
    }

    public function test_user_login_issues_a_sanctum_token_and_cannot_access_admin_routes(): void
    {
        $user = $this->createUser('user');

        $response = $this->postJson('/api/login', [
            'username' => $user->username,
            'password' => 'correct-password',
        ])->assertOk()
            ->assertJsonPath('0', 'user')
            ->assertJsonPath('1.role', 'user');

        $token = $response->json('1.api_token');
        $this->assertIsString($token);

        $this->withToken($token)->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('id', $user->id);

        $this->withToken($token)->getJson('/api/all_members')->assertForbidden();
        $this->postJson('/api/admin_login', [
            'username' => $user->username,
            'password' => 'correct-password',
        ])->assertOk()->assertSeeText('0');
    }

    public function test_member_two_factor_setup_is_encrypted_and_login_requires_a_code(): void
    {
        $user = $this->createUser('user', 'two-factor');
        $tenant = Tenant::findOrFail($user->tenant_id);
        $token = $user->createToken('two-factor-test', ['user'])->plainTextToken;
        $headers = ['X-Tenant-Slug' => $tenant->slug, 'Authorization' => 'Bearer '.$token];

        $this->withHeaders($headers)
            ->getJson('/api/user/security/two-factor')
            ->assertOk()
            ->assertExactJson(['enabled' => false]);

        $setup = $this->withHeaders($headers)
            ->postJson('/api/user/security/two-factor/setup')
            ->assertOk()
            ->assertJsonStructure(['secret', 'otpauth_url']);
        $secret = $setup->json('secret');
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        $this->assertDatabaseMissing('users', ['id' => $user->id, 'two_factor_secret' => $secret]);

        $this->withHeaders($headers)
            ->postJson('/api/user/security/two-factor/confirm', ['code' => '123456'])
            ->assertUnprocessable();
        $this->assertDatabaseHas('users', ['id' => $user->id, 'two_factor_enabled_at' => null]);

        $user->forceFill([
            'two_factor_secret' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',
            'two_factor_enabled_at' => now(),
        ])->save();

        $this->postJson('/api/login', [
            'username' => $user->username,
            'password' => 'correct-password',
        ], ['X-Tenant-Slug' => $tenant->slug])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The authenticator code is invalid or expired.');

        $this->postJson('/api/login/tenant-options', [
            'username' => $user->username,
            'password' => 'correct-password',
            'role' => 'user',
        ])->assertOk()->assertJsonPath('tenants.0.two_factor_enabled', true);
    }

    public function test_login_tenant_options_only_return_workspaces_with_matching_credentials(): void
    {
        $tenants = collect([
            Tenant::create(['name' => 'First Login Canteen', 'slug' => 'first-login-canteen', 'status' => 'active']),
            Tenant::create(['name' => 'Second Login Canteen', 'slug' => 'second-login-canteen', 'status' => 'active']),
            Tenant::create(['name' => 'Wrong Password Canteen', 'slug' => 'wrong-password-canteen', 'status' => 'active']),
            Tenant::create(['name' => 'Inactive Member Canteen', 'slug' => 'inactive-member-canteen', 'status' => 'active']),
            Tenant::create(['name' => 'Suspended Login Canteen', 'slug' => 'suspended-login-canteen', 'status' => 'suspended']),
        ]);
        $createAccount = function (
            Tenant $tenant,
            string $role,
            string $username,
            string $email,
            string $password = 'correct-password',
            string $status = 'active'
        ): User {
            app(TenantContext::class)->set($tenant);

            return User::create([
                'name' => $username,
                'username' => $username,
                'email' => $email,
                'phone' => random_int(1000000000, 9999999999),
                'token_no' => random_int(111111, 999999),
                'role' => $role,
                'status' => $status,
                'password' => Hash::make($password),
            ]);
        };

        $createAccount($tenants[0], 'user', 'shared-member', 'member@example.test');
        $createAccount($tenants[1], 'user', 'shared-member', 'member@example.test');
        $createAccount($tenants[2], 'user', 'shared-member', 'member@example.test', 'different-password');
        $createAccount($tenants[3], 'user', 'shared-member', 'member@example.test', 'correct-password', 'inactive');
        $createAccount($tenants[4], 'user', 'shared-member', 'member@example.test');
        $createAccount($tenants[0], 'admin', 'shared-admin', 'admin@example.test');
        $createAccount($tenants[1], 'admin', 'shared-admin', 'admin@example.test');

        $this->withoutHeader('X-Tenant-Slug')
            ->postJson('/api/login/tenant-options', [
                'username' => 'member@example.test',
                'password' => 'correct-password',
                'role' => 'user',
            ])
            ->assertOk()
            ->assertJsonCount(2, 'tenants')
            ->assertJsonFragment(['name' => $tenants[0]->name, 'slug' => $tenants[0]->slug])
            ->assertJsonFragment(['name' => $tenants[1]->name, 'slug' => $tenants[1]->slug])
            ->assertJsonMissingPath('tenants.0.id');

        $this->postJson('/api/login/tenant-options', [
            'username' => 'member@example.test',
            'password' => 'wrong-password',
            'role' => 'user',
        ])->assertUnauthorized();

        $this->postJson('/api/login/tenant-options', [
            'username' => 'admin@example.test',
            'password' => 'correct-password',
            'role' => 'admin',
        ])
            ->assertOk()
            ->assertJsonCount(2, 'tenants')
            ->assertJsonFragment(['name' => $tenants[0]->name, 'slug' => $tenants[0]->slug])
            ->assertJsonFragment(['name' => $tenants[1]->name, 'slug' => $tenants[1]->slug]);

        $this->withHeader('X-Tenant-Slug', $tenants[0]->slug)
            ->postJson('/api/login', [
                'username' => 'member@example.test',
                'password' => 'correct-password',
            ])
            ->assertOk()
            ->assertJsonPath('1.role', 'user');

        $this->withHeader('X-Tenant-Slug', $tenants[1]->slug)
            ->postJson('/api/admin_login', [
                'username' => 'admin@example.test',
                'password' => 'correct-password',
            ])
            ->assertOk()
            ->assertJsonPath('role', 'admin');
    }

    public function test_user_tokens_cannot_read_another_users_profile(): void
    {
        $owner = $this->createUser('user');
        $otherUser = $this->createUser('user', 'other');
        $token = $owner->createToken('test', ['user'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/GetUserProfile/'.$otherUser->id)
            ->assertForbidden();
    }

    public function test_platform_admin_token_can_access_platform_routes_without_tenant_users(): void
    {
        $tenantUser = $this->createUser('user', 'tenant-member');
        app(TenantContext::class)->clear();
        config([
            'platform.admin_email' => 'platform-admin@example.test',
            'platform.admin_password' => 'environment-password',
        ]);
        $platformAdmin = User::create([
            'tenant_id' => null,
            'name' => 'Platform Admin',
            'username' => 'platform-admin',
            'email' => 'platform-admin@example.test',
            'phone' => '1000000000',
            'token_no' => 999999,
            'role' => 'platform_admin',
            'status' => 'active',
            'password' => Hash::make('database-password'),
        ]);

        $login = $this->postJson('/api/platform/login', [
            'username' => $platformAdmin->email,
            'password' => 'environment-password',
        ])->assertOk()->assertJsonPath('role', 'platform_admin');

        $tenant = Tenant::findOrFail($tenantUser->tenant_id);
        $plan = SubscriptionPlan::create([
            'name' => 'Platform Test Plan',
            'slug' => 'platform-test-plan',
            'price' => 100,
            'currency' => 'BDT',
            'interval' => 'monthly',
            'trial_days' => 0,
            'active' => true,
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
            'amount' => 100,
            'currency' => 'BDT',
            'transaction_id' => 'PLATFORM-TEST-PAYMENT',
            'status' => 'Paid',
            'gateway' => 'sslcommerz',
        ]);

        app(TenantContext::class)->set($tenant);
        $this->withToken($login->json('api_token'))
            ->getJson('/api/platform/tenants')
            ->assertOk()
            ->assertJsonStructure(['data']);

        app(TenantContext::class)->set($tenant);
        $this->withToken($login->json('api_token'))
            ->getJson('/api/platform/payments')
            ->assertOk()
            ->assertJsonPath('data.0.transaction_id', 'PLATFORM-TEST-PAYMENT')
            ->assertJsonPath('data.0.tenant.name', $tenant->name)
            ->assertJsonPath('data.0.plan.name', $plan->name);

        $visibleUserIds = User::query()->pluck('id')->all();
        $this->assertContains($platformAdmin->id, $visibleUserIds);
        $this->assertNotContains($tenantUser->id, $visibleUserIds);
    }

    public function test_platform_login_uses_configured_credentials_and_provisions_identity(): void
    {
        app(TenantContext::class)->clear();
        config([
            'platform.admin_email' => 'platform-env@example.test',
            'platform.admin_password' => 'environment-password',
        ]);

        $this->postJson('/api/platform/login', [
            'username' => 'platform-env@example.test',
            'password' => 'environment-password',
        ])->assertOk()->assertJsonPath('role', 'platform_admin');

        $this->assertDatabaseHas('users', [
            'tenant_id' => null,
            'email' => 'platform-env@example.test',
            'role' => 'platform_admin',
        ]);
    }

    public function test_platform_login_rejects_credentials_that_do_not_match_environment(): void
    {
        config([
            'platform.admin_email' => 'platform-env@example.test',
            'platform.admin_password' => 'environment-password',
        ]);

        $this->postJson('/api/platform/login', [
            'username' => 'platform-env@example.test',
            'password' => 'incorrect-password',
        ])->assertUnauthorized();
    }

    public function test_platform_login_fails_when_environment_credentials_are_missing(): void
    {
        config(['platform.admin_email' => '', 'platform.admin_password' => '']);

        $this->postJson('/api/platform/login', [
            'username' => 'platform-env@example.test',
            'password' => 'environment-password',
        ])->assertServiceUnavailable();
    }

    public function test_admin_can_create_and_list_meal_orders_for_the_selected_date(): void
    {
        $admin = $this->createUser('admin', 'meal-date-admin');
        $member = $this->createUser('user', 'meal-date-member');
        MealRate::create([
            'lunch_expiry_time' => '12:00',
            'dinner_expiry_time' => '18:00',
            'lunch_rate' => 100,
            'lunch_rate_bangla' => '১০০',
            'dinner_rate' => 100,
            'dinner_rate_bangla' => '১০০',
            'total_rate' => 200,
        ]);
        $date = '2027-01-20';
        $token = $admin->createToken('meal-date-test', ['admin'])->plainTextToken;

        $this->withToken($token)->postJson('/api/AdminOrderDailyMeal', [
            'token_no' => (string) $member->token_no,
            'lunch' => 1,
            'dinner' => 0,
            'parcel' => 0,
            'meal_given_date' => $date,
        ])->assertOk();

        $this->assertDatabaseHas('order_meals', [
            'token_no' => (string) $member->token_no,
            'meal_given_date' => $date,
        ]);
        $adminOrderNotificationId = DB::table('notifications')
            ->where('tenant_id', $member->tenant_id)
            ->where('author_id', $admin->id)
            ->where('msg_title', 'Meal order placed')
            ->value('id');
        $this->assertNotNull($adminOrderNotificationId);
        $this->assertDatabaseHas('notification_details', [
            'tenant_id' => $member->tenant_id,
            'notification_id' => $adminOrderNotificationId,
            'user_id' => $member->id,
        ]);

        $nextDate = '2027-01-21';
        $this->withToken($token)->postJson('/api/AdminOrderDailyMeal', [
            'token_no' => (string) $member->token_no,
            'lunch' => 0,
            'dinner' => 1,
            'parcel' => 0,
            'meal_given_date' => $nextDate,
        ])->assertOk();

        $this->withToken($token)
            ->getJson('/api/GetTodayAllOrderInfo?date='.$date)
            ->assertOk()
            ->assertJsonCount(1);
        $this->withToken($token)
            ->getJson('/api/GetTodayAllOrderInfo?from_date='.$date.'&to_date='.$nextDate)
            ->assertOk()
            ->assertJsonCount(2);
    }

    public function test_users_can_place_orders_for_selected_future_dates_only(): void
    {
        $tenant = Tenant::query()->firstOrFail();
        $user = $this->createUser('user', 'future-meal-date-member');
        $plan = SubscriptionPlan::create([
            'name' => 'Future Meal Date Plan',
            'slug' => 'future-meal-date-plan',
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
        MealRate::create([
            'lunch_expiry_time' => '12:00',
            'dinner_expiry_time' => '18:00',
            'lunch_rate' => 100,
            'lunch_rate_bangla' => '১০০',
            'dinner_rate' => 100,
            'dinner_rate_bangla' => '১০০',
            'total_rate' => 200,
        ]);
        $futureDate = now('Asia/Dhaka')->addDays(3)->toDateString();
        $today = now('Asia/Dhaka')->toDateString();
        $token = $user->createToken('future-meal-date-test', ['user'])->plainTextToken;
        $order = [
            'token_no' => (string) $user->token_no,
            'lunch' => 1,
            'dinner' => 0,
            'parcel' => 0,
            'meal_given_date' => $futureDate,
        ];

        $this->withToken($token)
            ->postJson('/api/OrderDailyMeal', $order)
            ->assertOk();

        $this->assertDatabaseHas('order_meals', [
            'user_id' => $user->id,
            'meal_given_date' => $futureDate,
        ]);

        $orderId = DB::table('order_meals')->where('user_id', $user->id)->value('id');
        DB::table('order_meals')->where('id', $orderId)->update(['status' => 'Processing']);
        $this->withToken($token)
            ->postJson('/api/ChangeOrderedMeal', [
                'order_id' => $orderId,
                'token_no' => (string) $user->token_no,
                'lunch' => 0,
                'dinner' => 1,
                'parcel' => 0,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order_id');
        $this->withToken($token)
            ->getJson('/api/DeleteTodayOrderedMeal/'.$orderId)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order_id');
        $this->assertDatabaseHas('order_meals', ['id' => $orderId, 'status' => 'Processing']);

        DB::table('order_meals')->where('id', $orderId)->update(['status' => 'Pending']);
        $this->withToken($token)
            ->postJson('/api/ChangeOrderedMeal', [
                'order_id' => $orderId,
                'token_no' => (string) $user->token_no,
                'lunch' => 0,
                'dinner' => 1,
                'parcel' => 0,
            ])
            ->assertOk();
        $this->assertDatabaseHas('order_meals', [
            'id' => $orderId,
            'dinner' => 1,
            'meal_given_date' => $futureDate,
        ]);

        $this->withToken($token)
            ->getJson('/api/GetTodayOrderInfo/'.$user->id.'/'.$user->token_no.'?date='.$futureDate)
            ->assertOk()
            ->assertJsonPath('0.meal_given_date', $futureDate);
        $this->withToken($token)
            ->getJson('/api/GetTodayOrderInfo/'.$user->id.'/'.$user->token_no.'?from_date='.$futureDate.'&to_date='.$futureDate)
            ->assertOk()
            ->assertJsonPath('0.meal_given_date', $futureDate);

        $this->withToken($token)
            ->getJson('/api/DeleteTodayOrderedMeal/'.$orderId)
            ->assertOk();
        $this->assertSoftDeleted('order_meals', ['id' => $orderId]);

        $this->withToken($token)
            ->postJson('/api/OrderDailyMeal', array_merge($order, ['meal_given_date' => $today]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('meal_given_date');
    }

    public function test_member_edits_and_cancellation_respect_each_meal_cutoff(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2030-07-14 13:00:00', 'Asia/Dhaka'));
        [$user, $token, $orderId, $mealDate] = $this->createMemberOrderFixture('meal-cutoff', 1, 1);
        $ordersUrl = "/api/GetTodayOrderInfo/{$user->id}/{$user->token_no}?from_date={$mealDate}&to_date={$mealDate}";

        $this->withToken($token)
            ->getJson($ordersUrl)
            ->assertOk()
            ->assertJsonPath('0.lunch_editable', false)
            ->assertJsonPath('0.dinner_editable', true)
            ->assertJsonPath('0.details_editable', false)
            ->assertJsonPath('0.order_editable', true)
            ->assertJsonPath('0.cancel_editable', false);

        $this->withToken($token)
            ->postJson('/api/ChangeOrderedMeal', [
                'order_id' => $orderId,
                'token_no' => (string) $user->token_no,
                'lunch' => 1,
                'dinner' => 2,
                'parcel' => 0,
            ])
            ->assertOk();
        $this->assertDatabaseHas('order_meals', ['id' => $orderId, 'lunch' => 1, 'dinner' => 2]);

        $this->withToken($token)
            ->postJson('/api/ChangeOrderedMeal', [
                'order_id' => $orderId,
                'token_no' => (string) $user->token_no,
                'lunch' => 2,
                'dinner' => 2,
                'parcel' => 0,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('lunch');

        $this->withToken($token)
            ->getJson("/api/DeleteTodayOrderedMeal/{$orderId}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order_id');
        $this->assertNotSoftDeleted('order_meals', ['id' => $orderId]);
    }

    public function test_member_can_cancel_and_view_orders_in_history_without_blocking_a_new_order(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2030-07-14 13:00:00', 'Asia/Dhaka'));
        [$user, $token, $orderId, $mealDate] = $this->createMemberOrderFixture('meal-cancel', 0, 1);
        $ordersUrl = "/api/GetTodayOrderInfo/{$user->id}/{$user->token_no}?from_date={$mealDate}&to_date={$mealDate}";

        $this->withToken($token)
            ->getJson($ordersUrl.'&include_cancelled=1')
            ->assertOk()
            ->assertJsonPath('0.cancel_editable', true);

        $this->withToken($token)
            ->getJson("/api/DeleteTodayOrderedMeal/{$orderId}")
            ->assertOk();
        $this->assertSoftDeleted('order_meals', ['id' => $orderId]);
        $this->withToken($token)
            ->getJson($ordersUrl.'&include_cancelled=1')
            ->assertOk()
            ->assertJsonPath('0.status', 'Cancelled');

        $this->travelTo(\Illuminate\Support\Carbon::parse('2030-07-14 19:00:00', 'Asia/Dhaka'));
        $this->withToken($token)
            ->getJson("/api/RestoreTodayOrderedMeal/{$orderId}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order_id');
        $this->assertSoftDeleted('order_meals', ['id' => $orderId]);

        $this->travelTo(\Illuminate\Support\Carbon::parse('2030-07-14 13:00:00', 'Asia/Dhaka'));
        $this->withToken($token)
            ->getJson("/api/RestoreTodayOrderedMeal/{$orderId}")
            ->assertOk();
        $this->assertNotSoftDeleted('order_meals', ['id' => $orderId]);

        $this->withToken($token)
            ->getJson("/api/DeleteTodayOrderedMeal/{$orderId}")
            ->assertOk();
        $this->withToken($token)
            ->postJson('/api/OrderDailyMeal', [
                'token_no' => (string) $user->token_no,
                'lunch' => 0,
                'dinner' => 1,
                'parcel' => 0,
                'meal_given_date' => $mealDate,
            ])
            ->assertOk();
        $this->withToken($token)
            ->getJson("/api/RestoreTodayOrderedMeal/{$orderId}")
            ->assertConflict();
    }

    public function test_admin_delivery_management_is_tenant_scoped_and_keeps_inactive_partners(): void
    {
        $admin = $this->createUser('admin', 'delivery-management-admin');
        $tenant = Tenant::findOrFail($admin->tenant_id);
        $token = $admin->createToken('delivery-management-test', ['admin'])->plainTextToken;
        $otherTenant = Tenant::create([
            'name' => 'Other Delivery Workspace',
            'slug' => 'other-delivery-workspace',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($otherTenant);
        $otherPartner = DeliveryPartner::create([
            'name' => 'Other tenant courier',
            'phone' => '01700000000',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($tenant);

        $this->withToken($token)
            ->getJson('/api/delivery/management')
            ->assertOk()
            ->assertJsonPath('default_charge', 10)
            ->assertJsonCount(0, 'partners');

        $this->withToken($token)
            ->putJson('/api/delivery/settings', ['default_charge' => 25])
            ->assertOk()
            ->assertJsonPath('default_charge', 25);

        $partner = $this->withToken($token)
            ->postJson('/api/delivery/partners', [
                'name' => 'Local Courier',
                'phone' => '01711111111',
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'active')
            ->json();

        $this->withToken($token)
            ->putJson('/api/delivery/partners/'.$partner['id'], [
                'name' => 'Local Courier Updated',
                'phone' => '01711111111',
                'status' => 'inactive',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'inactive');

        $this->withToken($token)
            ->getJson('/api/delivery/management')
            ->assertOk()
            ->assertJsonCount(1, 'partners')
            ->assertJsonFragment(['name' => 'Local Courier Updated'])
            ->assertJsonMissing(['name' => 'Other tenant courier']);

        $this->withToken($token)
            ->putJson('/api/delivery/partners/'.$otherPartner->id, [
                'name' => 'Cross-tenant edit',
                'phone' => '01700000000',
                'status' => 'active',
            ])
            ->assertNotFound();
    }

    public function test_member_delivery_charge_is_server_configured_and_statement_breaks_it_out(): void
    {
        $admin = $this->createUser('admin', 'delivery-charge-admin');
        $member = $this->createUser('user', 'delivery-charge-member');
        $tenant = Tenant::findOrFail($member->tenant_id);
        app(TenantContext::class)->set($tenant);
        TenantDeliverySetting::updateOrCreate([], ['default_charge' => 25]);
        MealRate::create([
            'lunch_expiry_time' => '12:00',
            'dinner_expiry_time' => '18:00',
            'lunch_rate' => 100,
            'lunch_rate_bangla' => '১০০',
            'dinner_rate' => 100,
            'dinner_rate_bangla' => '১০০',
            'total_rate' => 200,
        ]);

        $userToken = $member->createToken('delivery-charge-member-test', ['user'])->plainTextToken;
        $futureDate = now('Asia/Dhaka')->addDays(3)->toDateString();
        $order = [
            'token_no' => (string) $member->token_no,
            'lunch' => 1,
            'dinner' => 0,
            'parcel' => 1,
            'meal_given_date' => $futureDate,
        ];

        $this->withToken($userToken)
            ->getJson('/api/delivery/config')
            ->assertOk()
            ->assertJsonPath('default_charge', 25);

        $this->withToken($userToken)
            ->postJson('/api/OrderDailyMeal', $order + ['delivery_charge' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('delivery_charge');

        $this->withToken($userToken)
            ->postJson('/api/OrderDailyMeal', $order)
            ->assertOk();

        $this->withToken($userToken)
            ->postJson('/api/OrderDailyMeal', $order)
            ->assertConflict()
            ->assertJsonPath(
                'message',
                "An order already exists for this member on {$futureDate}. Choose another date or update the existing order."
            );

        $memberOrderNotificationId = DB::table('notifications')
            ->where('tenant_id', $tenant->id)
            ->where('author_id', $member->id)
            ->where('msg_title', 'New meal order')
            ->value('id');
        $this->assertNotNull($memberOrderNotificationId);
        $this->assertDatabaseHas('notification_details', [
            'tenant_id' => $tenant->id,
            'notification_id' => $memberOrderNotificationId,
            'user_id' => $admin->id,
        ]);

        $orderId = DB::table('order_meals')->where('user_id', $member->id)->value('id');
        $this->assertDatabaseHas('order_meals', [
            'id' => $orderId,
            'delivery_charge' => 25,
            'total_amount' => 125,
            'status' => 'Pending',
        ]);

        Sanctum::actingAs($admin, ['admin']);
        $this->postJson('/api/ChangeMealStatus', [
            'order_id' => $orderId,
            'meal_status' => 'Processing',
        ])->assertOk();
        $this->postJson('/api/ChangeMealStatus', [
            'order_id' => $orderId,
            'meal_status' => 'Completed',
        ])
            ->assertOk();
        $statusNotificationId = DB::table('notifications')
            ->where('tenant_id', $tenant->id)
            ->where('author_id', $admin->id)
            ->where('msg_title', 'Meal status updated')
            ->value('id');
        $this->assertNotNull($statusNotificationId);
        $this->assertDatabaseHas('notification_details', [
            'tenant_id' => $tenant->id,
            'notification_id' => $statusNotificationId,
            'user_id' => $member->id,
        ]);

        $this->assertDatabaseHas('monthly_statements', [
            'tenant_id' => $tenant->id,
            'token_no' => $member->token_no,
            'total_delivery_charge' => 25,
            'total_cost' => 125,
        ]);
    }

    public function test_admin_can_assign_a_partner_and_override_a_home_delivery_charge(): void
    {
        $admin = $this->createUser('admin', 'delivery-order-admin');
        $member = $this->createUser('user', 'delivery-order-member');
        $tenant = Tenant::findOrFail($admin->tenant_id);
        app(TenantContext::class)->set($tenant);
        TenantDeliverySetting::updateOrCreate([], ['default_charge' => 10]);
        $partner = DeliveryPartner::create([
            'name' => 'Canteen Courier',
            'phone' => '01722222222',
            'status' => 'active',
        ]);
        $otherTenant = Tenant::create([
            'name' => 'Foreign Courier Workspace',
            'slug' => 'foreign-courier-workspace',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($otherTenant);
        $foreignPartner = DeliveryPartner::create([
            'name' => 'Foreign Courier',
            'phone' => '01733333333',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set($tenant);
        MealRate::create([
            'lunch_expiry_time' => '12:00',
            'dinner_expiry_time' => '18:00',
            'lunch_rate' => 100,
            'lunch_rate_bangla' => '১০০',
            'dinner_rate' => 100,
            'dinner_rate_bangla' => '১০০',
            'total_rate' => 200,
        ]);

        $token = $admin->createToken('delivery-order-admin-test', ['admin'])->plainTextToken;
        $date = now('Asia/Dhaka')->addDays(3)->toDateString();
        $this->withToken($token)
            ->postJson('/api/AdminOrderDailyMeal', [
                'token_no' => (string) $member->token_no,
                'lunch' => 1,
                'dinner' => 0,
                'parcel' => 1,
                'delivery_partner_id' => $foreignPartner->id,
                'delivery_charge' => 30,
                'meal_given_date' => $date,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('delivery_partner_id');

        $this->withToken($token)
            ->postJson('/api/AdminOrderDailyMeal', [
                'token_no' => (string) $member->token_no,
                'lunch' => 1,
                'dinner' => 0,
                'parcel' => 1,
                'delivery_partner_id' => $partner->id,
                'delivery_charge' => 30,
                'meal_given_date' => $date,
            ])
            ->assertOk();

        $orderId = DB::table('order_meals')->where('user_id', $member->id)->value('id');
        $this->assertDatabaseHas('order_meals', [
            'id' => $orderId,
            'delivery_partner_id' => $partner->id,
            'delivery_charge' => 30,
            'total_amount' => 130,
        ]);

        $this->withToken($token)
            ->getJson('/api/GetTodayAllOrderInfo?date='.$date)
            ->assertOk()
            ->assertJsonPath('0.delivery_partner.name', 'Canteen Courier');

        $this->withToken($token)
            ->postJson('/api/ChangeMealStatus', [
                'order_id' => $orderId,
                'meal_status' => 'Processing',
            ])
            ->assertOk();

        $this->withToken($token)
            ->postJson('/api/ChangeMealStatus', [
                'order_id' => $orderId,
                'meal_status' => 'Completed',
            ])
            ->assertOk();

        $this->withToken($token)
            ->postJson('/api/AdminChangeOrderedMeal', [
                'order_id' => $orderId,
                'token_no' => (string) $member->token_no,
                'lunch' => 1,
                'dinner' => 0,
                'parcel' => 1,
                'delivery_partner_id' => $partner->id,
                'delivery_charge' => 35,
                'meal_given_date' => $date,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order_id');

        $this->assertDatabaseHas('order_meals', [
            'id' => $orderId,
            'delivery_partner_id' => $partner->id,
            'delivery_charge' => 30,
            'total_amount' => 130,
        ]);

        $this->withToken($token)
            ->getJson('/api/DeleteTodayOrderedMeal/'.$orderId)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order_id');

        $this->assertDatabaseHas('monthly_statements', [
            'tenant_id' => $tenant->id,
            'token_no' => $member->token_no,
            'total_delivery_charge' => 30,
            'total_cost' => 130,
        ]);
    }

    public function test_platform_admin_can_create_update_and_delete_tenant_users_and_workspaces(): void
    {
        Event::fake([TenantDataChanged::class, UserAccessRevoked::class]);
        $pusherConfiguration = \Mockery::mock(PusherConfiguration::class);
        $pusherConfiguration->shouldReceive('apply')->andReturn(true);
        $this->app->instance(PusherConfiguration::class, $pusherConfiguration);

        $tenant = Tenant::query()->firstOrFail();
        app(TenantContext::class)->set($tenant);
        $this->createUser('user', 'tenant-count-check');
        $platformAdmin = $this->createPlatformAdmin();
        $token = $platformAdmin->createToken('platform-test', ['platform_admin'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/platform/tenants')
            ->assertOk()
            ->assertJsonPath('data.0.users_count', 1);

        $newPlan = SubscriptionPlan::create([
            'name' => 'Updated Tenant Plan',
            'slug' => 'updated-tenant-plan',
            'price' => 250,
            'currency' => 'BDT',
            'interval' => 'monthly',
            'trial_days' => 0,
            'active' => true,
        ]);
        $this->withToken($token)
            ->patchJson('/api/platform/tenants/'.$tenant->id, [
                'name' => 'Updated platform tenant',
                'slug' => 'updated-platform-tenant',
                'status' => 'suspended',
                'plan_id' => $newPlan->id,
            ])
            ->assertOk()
            ->assertJsonPath('name', 'Updated platform tenant')
            ->assertJsonPath('status', 'suspended')
            ->assertJsonPath('subscriptions.0.plan_id', $newPlan->id);

        $createdUser = $this->withToken($token)
            ->postJson('/api/platform/tenants/'.$tenant->id.'/users', [
                'name' => 'Platform-created member',
                'username' => 'platform-created-member',
                'email' => 'platform-created-member@example.test',
                'phone' => '1200000001',
                'role' => 'user',
                'status' => 'active',
                'password' => 'very-secure-password',
                'password_confirmation' => 'very-secure-password',
            ])
            ->assertCreated()
            ->assertJsonPath('data.username', 'platform-created-member')
            ->assertJsonMissingPath('data.password')
            ->json('data');
        $createdUserModel = User::withoutGlobalScopes()->findOrFail($createdUser['id']);
        $createdUserToken = $createdUserModel->createToken('platform-status-test')->accessToken;

        $this->withToken($token)
            ->patchJson('/api/platform/tenants/'.$tenant->id.'/users/'.$createdUser['id'], [
                'status' => 'inactive',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $createdUserToken->id]);
        Event::assertDispatched(
            UserAccessRevoked::class,
            fn (UserAccessRevoked $event) => $event->userId === (int) $createdUser['id'] && $event->reason === 'suspended'
        );

        Mail::fake();
        $this->withToken($token)
            ->postJson('/api/platform/tenants/'.$tenant->id.'/users/'.$createdUser['id'].'/password-reset')
            ->assertOk();
        Mail::assertSent(VerificationMail::class);

        $this->withToken($token)
            ->deleteJson('/api/platform/tenants/'.$tenant->id.'/users/'.$createdUser['id'])
            ->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $createdUser['id']]);

        $plan = SubscriptionPlan::query()->where('slug', 'starter')->firstOrFail();
        $createdWorkspace = $this->withToken($token)
            ->postJson('/api/platform/tenants', [
                'tenant_name' => 'Platform Created Canteen',
                'name' => 'Workspace owner',
                'username' => 'workspace-owner',
                'email' => 'workspace-owner@example.test',
                'phone' => '1200000002',
                'password' => 'very-secure-password',
                'password_confirmation' => 'very-secure-password',
                'plan_id' => $plan->id,
            ])
            ->assertCreated()
            ->assertJsonPath('tenant.slug', 'platform-created-canteen')
            ->json('tenant');

        $this->withToken($token)
            ->deleteJson('/api/platform/tenants/'.$createdWorkspace['id'])
            ->assertOk();
        $this->assertDatabaseMissing('tenants', ['id' => $createdWorkspace['id']]);
        $this->assertDatabaseMissing('users', ['tenant_id' => $createdWorkspace['id']]);
        $this->assertDatabaseMissing('admin_profile', ['tenant_id' => $createdWorkspace['id']]);
    }

    public function test_public_tenant_registration_still_creates_a_workspace_and_owner_token(): void
    {
        Mail::fake();
        Tenant::create([
            'name' => 'Existing Public Signup Canteen',
            'slug' => 'public-signup-canteen',
            'status' => 'active',
        ]);
        $email = 'public-signup-owner@example.test';
        $this->postJson('/api/tenant/register/send-otp', [
            'email' => $email,
            'name' => 'Public Signup Owner',
        ])->assertOk();

        $otp = null;
        Mail::assertSent(TenantSignupVerificationMail::class, function (TenantSignupVerificationMail $mail) use (&$otp, $email) {
            $otp = $mail->otp;

            return $mail->hasTo($email);
        });
        $this->assertIsString($otp);

        $this->postJson('/api/tenant/register/verify-otp', [
            'email' => $email,
            'otp' => '000000',
        ])->assertUnprocessable();

        $signupToken = $this->postJson('/api/tenant/register/verify-otp', [
            'email' => $email,
            'otp' => $otp,
        ])->assertOk()->json('signup_token');

        $response = $this->postJson('/api/tenant/register', [
            'tenant_name' => 'Public Signup Canteen',
            'name' => 'Public Signup Owner',
            'username' => 'public-signup-owner',
            'email' => $email,
            'phone' => '1200000003',
            'password' => 'very-secure-password',
            'password_confirmation' => 'very-secure-password',
            'signup_token' => $signupToken,
        ])->assertCreated()
            ->assertJsonPath('tenant.slug', 'public-signup-canteen-2')
            ->assertJsonPath('user.role', 'admin');

        $tenantId = $response->json('tenant.id');
        $this->assertIsString($response->json('api_token'));
        $this->assertDatabaseHas('users', [
            'tenant_id' => $tenantId,
            'username' => 'public-signup-owner',
            'role' => 'admin',
        ]);
        $this->assertDatabaseHas('admin_profile', ['tenant_id' => $tenantId]);
        $this->assertDatabaseHas('meal_rates', ['tenant_id' => $tenantId]);
        $this->assertDatabaseHas('tenant_subscriptions', ['tenant_id' => $tenantId]);
        $this->assertNotNull(TenantSignupVerification::where('email', $email)->value('consumed_at'));

        $this->postJson('/api/tenant/register', [
            'tenant_name' => 'Another Signup Canteen',
            'name' => 'Another Signup Owner',
            'username' => 'another-signup-owner',
            'email' => $email,
            'phone' => '1200000004',
            'password' => 'very-secure-password',
            'password_confirmation' => 'very-secure-password',
            'signup_token' => $signupToken,
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'Verify this email address before creating a workspace.');
    }

    public function test_tenant_signup_otp_allows_only_five_incorrect_attempts(): void
    {
        Mail::fake();
        $email = 'signup-otp-limit@example.test';
        $this->postJson('/api/tenant/register/send-otp', ['email' => $email])->assertOk();

        $otp = null;
        Mail::assertSent(TenantSignupVerificationMail::class, function (TenantSignupVerificationMail $mail) use (&$otp) {
            $otp = $mail->otp;

            return true;
        });

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/tenant/register/verify-otp', [
                'email' => $email,
                'otp' => $otp === '000000' ? '000001' : '000000',
            ])->assertUnprocessable();
        }

        $this->postJson('/api/tenant/register/verify-otp', [
            'email' => $email,
            'otp' => $otp,
        ])->assertUnprocessable();
        $this->assertDatabaseHas('tenant_signup_verifications', [
            'email' => $email,
            'attempts' => 5,
            'verified_at' => null,
        ]);
    }

    public function test_tenant_signup_otp_can_be_resent_and_verification_retried(): void
    {
        Mail::fake();
        $email = 'signup-otp-resend@example.test';
        $this->postJson('/api/tenant/register/send-otp', ['email' => $email])->assertOk();
        $firstVerification = TenantSignupVerification::where('email', $email)->firstOrFail();

        $this->travel(61)->seconds();
        $this->postJson('/api/tenant/register/resend-otp', ['email' => $email])->assertOk();

        $this->assertNotNull($firstVerification->fresh()->consumed_at);
        $codes = [];
        Mail::assertSent(TenantSignupVerificationMail::class, function (TenantSignupVerificationMail $mail) use (&$codes, $email) {
            if ($mail->hasTo($email)) {
                $codes[] = $mail->otp;
            }

            return $mail->hasTo($email);
        });
        $this->assertCount(2, $codes);

        $firstToken = $this->postJson('/api/tenant/register/verify-otp', [
            'email' => $email,
            'otp' => $codes[1],
        ])->assertOk()->json('signup_token');

        $retryToken = $this->postJson('/api/tenant/register/verify-otp', [
            'email' => $email,
            'otp' => $codes[1],
        ])->assertOk()->json('signup_token');

        $this->assertNotSame($firstToken, $retryToken);
        $this->assertSame(
            hash('sha256', $retryToken),
            TenantSignupVerification::where('email', $email)->latest('id')->value('signup_token_hash')
        );
    }

    public function test_public_tenant_list_only_returns_active_tenants_without_a_tenant_header(): void
    {
        $existingTenant = Tenant::query()->firstOrFail();
        $existingTenant->update(['name' => 'Beta Canteen', 'status' => 'active']);
        DB::table('admin_profile')->updateOrInsert(
            ['tenant_id' => $existingTenant->id],
            [
                'shop_name' => $existingTenant->name,
                'shop_address' => 'Mirpur, Dhaka',
                'shop_owner' => 'Beta Owner',
                'username' => 'beta-owner',
                'owner_phone' => '1200000021',
                'owner_email' => 'beta-owner@example.test',
            ]
        );
        Tenant::create([
            'name' => 'Alpha Canteen',
            'slug' => 'alpha-canteen',
            'status' => 'active',
        ]);
        Tenant::create([
            'name' => 'Suspended Canteen',
            'slug' => 'suspended-canteen',
            'status' => 'suspended',
        ]);

        $this->withoutHeader('X-Tenant-Slug')
            ->getJson('/api/public/tenants')
            ->assertOk()
            ->assertJsonCount(2, 'tenants')
            ->assertJsonPath('tenants.0.slug', 'alpha-canteen')
            ->assertJsonPath('tenants.1.slug', $existingTenant->slug)
            ->assertJsonPath('tenants.1.location', 'Mirpur, Dhaka')
            ->assertJsonMissing(['name' => 'Suspended Canteen']);
    }

    public function test_member_signup_verifies_email_and_creates_an_inactive_member_for_admin_approval(): void
    {
        Mail::fake();
        $tenant = Tenant::query()->firstOrFail();
        $email = 'member-self-signup@example.test';
        $this->withoutHeader('X-Tenant-Slug')
            ->postJson('/api/member/register/send-otp', [
                'tenant_slug' => $tenant->slug,
                'email' => $email,
                'name' => 'Self Signup Member',
            ])
            ->assertOk();

        $otp = null;
        Mail::assertSent(MemberSignupVerificationMail::class, function (MemberSignupVerificationMail $mail) use (&$otp, $email, $tenant) {
            $otp = $mail->otp;

            return $mail->hasTo($email) && $mail->canteenName === $tenant->name;
        });
        $this->assertIsString($otp);

        $this->postJson('/api/member/register/verify-otp', [
            'tenant_slug' => $tenant->slug,
            'email' => $email,
            'otp' => $otp === '000000' ? '000001' : '000000',
        ])->assertUnprocessable();

        $signupToken = $this->postJson('/api/member/register/verify-otp', [
            'tenant_slug' => $tenant->slug,
            'email' => $email,
            'otp' => $otp,
        ])->assertOk()->json('signup_token');

        $this->postJson('/api/member/register', [
            'tenant_slug' => $tenant->slug,
            'name' => 'Self Signup Member',
            'username' => 'self-signup-member',
            'email' => $email,
            'phone' => '1900000011',
            'password' => 'member-signup-password',
            'password_confirmation' => 'member-signup-password',
            'signup_token' => $signupToken,
        ])->assertCreated()
            ->assertJsonPath('message', 'Signup request received. The canteen admin must approve your account before you can sign in.');

        $this->assertDatabaseHas('users', [
            'tenant_id' => $tenant->id,
            'username' => 'self-signup-member',
            'email' => $email,
            'role' => 'user',
            'status' => 'inactive',
        ]);
        $this->assertNotNull(MemberSignupVerification::where('tenant_id', $tenant->id)
            ->where('email', $email)
            ->value('consumed_at'));

        $this->postJson('/api/member/register', [
            'tenant_slug' => $tenant->slug,
            'name' => 'Self Signup Member',
            'username' => 'another-self-signup-member',
            'email' => 'replayed-member-signup@example.test',
            'phone' => '1900000012',
            'password' => 'member-signup-password',
            'password_confirmation' => 'member-signup-password',
            'signup_token' => $signupToken,
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'Verify this email address before requesting membership.');
    }

    public function test_member_signup_rejects_suspended_canteens(): void
    {
        $tenant = Tenant::query()->firstOrFail();
        $tenant->update(['status' => 'suspended']);

        $this->withoutHeader('X-Tenant-Slug')
            ->postJson('/api/member/register/send-otp', [
                'tenant_slug' => $tenant->slug,
                'email' => 'suspended-member@example.test',
                'name' => 'Suspended Member',
            ])
            ->assertNotFound();
    }

    public function test_platform_impersonation_is_audited_expires_and_can_be_ended_by_target(): void
    {
        $tenant = Tenant::query()->firstOrFail();
        app(TenantContext::class)->set($tenant);
        $target = $this->createUser('user', 'impersonation-target');
        $platformAdmin = $this->createPlatformAdmin();
        $platformToken = $platformAdmin->createToken('platform-test', ['platform_admin'])->plainTextToken;

        $response = $this->withToken($platformToken)
            ->postJson('/api/platform/impersonations', [
                'user_id' => $target->id,
                'reason' => 'Investigate support ticket 123',
            ])
            ->assertCreated()
            ->assertJsonPath('user.id', $target->id)
            ->assertJsonPath('tenant.slug', $tenant->slug);

        $impersonationId = $response->json('id');
        $impersonationToken = $response->json('api_token');
        $this->assertDatabaseHas('platform_impersonations', [
            'id' => $impersonationId,
            'platform_admin_id' => $platformAdmin->id,
            'platform_admin_username' => $platformAdmin->username,
            'target_user_id' => $target->id,
            'target_username' => $target->username,
            'tenant_id' => $tenant->id,
            'tenant_name' => $tenant->name,
            'tenant_slug' => $tenant->slug,
            'reason' => 'Investigate support ticket 123',
            'ended_at' => null,
        ]);
        $expiresAt = \Illuminate\Support\Carbon::parse($response->json('expires_at'));
        $this->assertTrue($expiresAt->between(now()->addMinutes(14), now()->addMinutes(16)));

        $this->withHeader('X-Tenant-Slug', $tenant->slug)
            ->withToken($impersonationToken)
            ->postJson('/api/impersonations/'.$impersonationId.'/end')
            ->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $target->id,
            'name' => 'platform-impersonation',
        ]);
        $this->assertNotNull(DB::table('platform_impersonations')->where('id', $impersonationId)->value('ended_at'));
    }

    public function test_password_reset_requires_a_verified_one_time_token_and_revokes_sessions(): void
    {
        Mail::fake();
        $user = $this->createUser('user');
        $user->createToken('old-session');

        $this->postJson('/api/ResetPassword', [
            'email' => $user->email,
            'password' => 'new-secure-password',
        ])->assertUnprocessable();

        $otp = OTPModel::create([
            'email' => $user->email,
            'otp' => Hash::make('123456'),
            'date' => now()->toDateString(),
            'time' => now()->format('H:i:s'),
            'expires_at' => now()->addMinutes(5),
        ]);

        $resetToken = $this->postJson('/api/OTPVerification', [
            'email' => $user->email,
            'otp' => '123456',
        ])->assertOk()->json('reset_token');

        $this->assertIsString($resetToken);

        $this->postJson('/api/ResetPassword', [
            'email' => $user->email,
            'password' => 'new-secure-password',
            'reset_token' => $resetToken,
        ])->assertOk()->assertSeeText('1');

        $this->assertTrue(Hash::check('new-secure-password', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->assertDatabaseMissing('email_otp_verification', ['id' => $otp->id]);
    }

    public function test_member_details_never_return_a_password_hash(): void
    {
        $admin = $this->createUser('admin');
        $member = $this->createUser('user', 'member');
        $token = $admin->createToken('admin-test', ['admin'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/view_member_by_id/'.$member->id)
            ->assertOk()
            ->assertJsonMissingPath('password');
    }

    public function test_payment_changes_keep_monthly_statement_totals_consistent(): void
    {
        $admin = $this->createUser('admin');
        $member = $this->createUser('user', 'payment-member');
        $token = $admin->createToken('admin-test', ['admin'])->plainTextToken;
        $year = 2026;

        foreach (['January', 'February'] as $month) {
            \Illuminate\Support\Facades\DB::table('monthly_statements')->insert([
                'tenant_id' => $member->tenant_id,
                'year' => $year,
                'month' => $month,
                'token_no' => $member->token_no,
                'total_lunch' => 0,
                'lunch_cost' => 0,
                'total_dinner' => 0,
                'dinner_cost' => 0,
                'total_meal' => 0,
                'total_cost' => 100,
                'total_payment' => 0,
                'give' => 100,
                'take' => 0,
            ]);
        }

        DB::table('payments')->insert([
            'tenant_id' => $member->tenant_id,
            'year' => $year,
            'month' => 'January',
            'name' => $member->name,
            'token_no' => $member->token_no,
            'email' => $member->email,
            'phone' => $member->phone,
            'amount' => 999,
            'transaction_id' => 'PENDING-STATEMENT-TEST',
            'status' => 'Pending',
            'currency' => 'BDT',
            'payment_date' => now('Asia/Dhaka')->toDateString(),
            'payment_time' => now('Asia/Dhaka')->format('h:i:sa'),
        ]);

        $this->withToken($token)->postJson('/api/AddPayment', [
            'token_no' => $member->token_no,
            'year' => $year,
            'month' => 'January',
            'status' => 'Paid',
            'amount' => 25,
        ])->assertOk()->assertSeeText('1');

        $paymentReceivedNotificationId = DB::table('notifications')
            ->where('tenant_id', $member->tenant_id)
            ->where('author_id', $admin->id)
            ->where('msg_title', 'Payment received')
            ->value('id');
        $this->assertNotNull($paymentReceivedNotificationId);
        $this->assertDatabaseHas('notification_details', [
            'tenant_id' => $member->tenant_id,
            'notification_id' => $paymentReceivedNotificationId,
            'user_id' => $member->id,
        ]);

        $paymentId = DB::table('payments')->where('status', 'Paid')->value('id');
        $this->withToken($token)->postJson('/api/EditPayment', [
            'payment_id' => $paymentId,
            'token_no' => $member->token_no,
            'year' => $year,
            'month' => 'February',
            'status' => 'Paid',
            'amount' => 150,
        ])->assertOk()->assertSeeText('1');

        $paymentUpdatedNotificationId = DB::table('notifications')
            ->where('tenant_id', $member->tenant_id)
            ->where('author_id', $admin->id)
            ->where('msg_title', 'Payment updated')
            ->value('id');
        $this->assertNotNull($paymentUpdatedNotificationId);
        $this->assertDatabaseHas('notification_details', [
            'tenant_id' => $member->tenant_id,
            'notification_id' => $paymentUpdatedNotificationId,
            'user_id' => $member->id,
        ]);

        $this->assertStatementTotals($member->token_no, $year, 'January', 0, 100, 0);
        $this->assertStatementTotals($member->token_no, $year, 'February', 150, 0, 50);

        $this->withToken($token)->deleteJson('/api/DeletePayment/'.$paymentId)
            ->assertOk()->assertSeeText('1');

        $this->assertStatementTotals($member->token_no, $year, 'February', 0, 100, 0);
    }

    public function test_database_constraints_enforce_unique_business_keys_and_notification_relations(): void
    {
        $user = $this->createUser('user', 'unique-keys');

        $this->assertConstraintViolation(fn () => DB::table('users')->insert([
            'tenant_id' => $user->tenant_id,
            'name' => 'Duplicate token',
            'username' => 'different-username',
            'email' => 'different-token@example.test',
            'phone' => '1000000001',
            'token_no' => $user->token_no,
            'role' => 'user',
            'status' => 'active',
            'password' => Hash::make('correct-password'),
        ]));

        DB::table('monthly_statements')->insert($statement = [
            'tenant_id' => $user->tenant_id,
            'year' => 2026,
            'month' => 'November',
            'token_no' => $user->token_no,
            'total_lunch' => 0,
            'lunch_cost' => 0,
            'total_dinner' => 0,
            'dinner_cost' => 0,
            'total_meal' => 0,
            'total_cost' => 0,
            'total_payment' => 0,
            'give' => 0,
            'take' => 0,
        ]);
        $this->assertConstraintViolation(fn () => DB::table('monthly_statements')->insert($statement));

        $notificationId = DB::table('notifications')->insertGetId([
            'tenant_id' => $user->tenant_id,
            'author_id' => $user->id,
            'author_name' => $user->name,
            'msg_title' => 'Test',
            'msg_body' => 'Test',
            'create_date' => now()->toDateString(),
            'create_time' => now()->format('H:i:s'),
        ]);
        $recipient = [
            'tenant_id' => $user->tenant_id,
            'notification_id' => $notificationId,
            'user_id' => $user->id,
            'status' => 'Unread',
            'create_date' => now()->toDateString(),
            'create_time' => now()->format('H:i:s'),
        ];
        DB::table('notification_details')->insert($recipient);
        $this->assertConstraintViolation(fn () => DB::table('notification_details')->insert($recipient));

        DB::table('users')->where('id', $user->id)->delete();
        $this->assertDatabaseMissing('notification_details', ['notification_id' => $notificationId]);
    }

    public function test_order_meals_require_an_existing_user_and_cascade_on_user_deletion(): void
    {
        $user = $this->createUser('user', 'order-owner');
        $order = [
            'tenant_id' => $user->tenant_id,
            'user_id' => $user->id,
            'token_no' => $user->token_no,
            'lunch' => 1,
            'lunch_amount' => 10,
            'dinner' => 0,
            'dinner_amount' => 0,
            'total_meal' => 1,
            'delivery_charge' => 0,
            'total_amount' => 10,
            'is_parcel' => 'No',
            'status' => 'Completed',
            'meal_given_date' => now('Asia/Dhaka')->toDateString(),
        ];
        $orderId = DB::table('order_meals')->insertGetId($order);
        $invalidOrder = $order;
        $invalidOrder['user_id'] = $user->id + 1000000;

        $this->assertConstraintViolation(fn () => DB::table('order_meals')->insert($invalidOrder));

        DB::table('users')->where('id', $user->id)->delete();

        $this->assertDatabaseMissing('order_meals', ['id' => $orderId]);
    }

    public function test_count_summary_uses_one_order_aggregate_query(): void
    {
        $user = $this->createUser('user', 'summary');
        $now = now('Asia/Dhaka');
        $date = $now->toDateString();

        DB::table('meal_rates')->insert([
            'tenant_id' => $user->tenant_id,
            'lunch_expiry_time' => '10:00',
            'dinner_expiry_time' => '17:00',
            'lunch_rate' => 10,
            'lunch_rate_bangla' => '10',
            'dinner_rate' => 20,
            'dinner_rate_bangla' => '20',
            'total_rate' => 30,
        ]);

        DB::table('order_meals')->insert([
            [
                'tenant_id' => $user->tenant_id,
                'user_id' => $user->id,
                'token_no' => $user->token_no,
                'lunch' => 2,
                'lunch_amount' => 20,
                'dinner' => 1,
                'dinner_amount' => 20,
                'total_meal' => 3,
                'delivery_charge' => 5,
                'total_amount' => 45,
                'is_parcel' => 'Yes',
                'status' => 'Completed',
                'meal_given_date' => $date,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tenant_id' => $user->tenant_id,
                'user_id' => $user->id,
                'token_no' => $user->token_no,
                'lunch' => 1,
                'lunch_amount' => 10,
                'dinner' => 3,
                'dinner_amount' => 60,
                'total_meal' => 4,
                'delivery_charge' => 0,
                'total_amount' => 70,
                'is_parcel' => 'No',
                'status' => 'Pending',
                'meal_given_date' => $date,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('payments')->insert([
            'tenant_id' => $user->tenant_id,
            'year' => $now->year,
            'month' => $now->format('F'),
            'name' => $user->name,
            'token_no' => (string) $user->token_no,
            'email' => $user->email,
            'phone' => $user->phone,
            'amount' => 25,
            'transaction_id' => 'SUMMARY-TEST-TRANSACTION',
            'status' => 'Complete',
            'currency' => 'BDT',
            'payment_date' => $date,
            'payment_time' => $now->format('h:i:sa'),
        ]);
        DB::table('payments')->insert([
            'tenant_id' => $user->tenant_id,
            'year' => $now->year,
            'month' => $now->format('F'),
            'name' => $user->name,
            'token_no' => (string) $user->token_no,
            'email' => $user->email,
            'phone' => $user->phone,
            'amount' => 100,
            'transaction_id' => 'SUMMARY-PROCESSING-TEST',
            'status' => 'Processing',
            'currency' => 'BDT',
            'payment_date' => $date,
            'payment_time' => $now->format('h:i:sa'),
        ]);
        DB::table('payments')->insert([
            'tenant_id' => $user->tenant_id,
            'year' => $now->year,
            'month' => $now->format('F'),
            'name' => $user->name,
            'token_no' => $user->token_no,
            'email' => $user->email,
            'phone' => $user->phone,
            'amount' => 500,
            'transaction_id' => 'SUMMARY-PENDING-TEST',
            'status' => 'Pending',
            'currency' => 'BDT',
            'payment_date' => $date,
            'payment_time' => $now->format('h:i:sa'),
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $summary = (new OrderMealController())->CountSummary($user->token_no);
        $orderAggregateQueries = collect(DB::getQueryLog())
            ->filter(fn ($query) => str_contains($query['query'], 'order_meals'))
            ->count();
        DB::disableQueryLog();

        $this->assertSame(1, $orderAggregateQueries);
        $this->assertSame(2, (int) $summary['total_lunch']);
        $this->assertSame(1, (int) $summary['total_dinner']);
        $this->assertEquals(45, $summary['total_cost']);
        $this->assertEquals(25, $summary['total_payment']);
        $this->assertEquals(20, $summary['give']);
        $this->assertEquals(0, $summary['take']);
    }

    public function test_order_status_updates_recalculate_monthly_totals(): void
    {
        $admin = $this->createUser('admin', 'order-status-admin');
        $member = $this->createUser('user', 'order-status-member');
        $date = now('Asia/Dhaka')->toDateString();
        $year = now('Asia/Dhaka')->year;
        $month = now('Asia/Dhaka')->format('F');

        MealRate::create([
            'lunch_expiry_time' => '12:00',
            'dinner_expiry_time' => '18:00',
            'lunch_rate' => 100,
            'lunch_rate_bangla' => '১০০',
            'dinner_rate' => 100,
            'dinner_rate_bangla' => '১০০',
            'total_rate' => 200,
        ]);
        $orderId = DB::table('order_meals')->insertGetId([
            'tenant_id' => $member->tenant_id,
            'user_id' => $member->id,
            'token_no' => $member->token_no,
            'lunch' => 1,
            'lunch_amount' => 100,
            'dinner' => 0,
            'dinner_amount' => 0,
            'total_meal' => 1,
            'delivery_charge' => 0,
            'total_amount' => 100,
            'is_parcel' => 'No',
            'status' => 'Pending',
            'meal_given_date' => $date,
        ]);
        $token = $admin->createToken('order-status-test', ['admin'])->plainTextToken;

        $this->withToken($token)->postJson('/api/ChangeMealStatus', [
            'order_id' => $orderId,
            'meal_status' => 'Completed',
        ])->assertUnprocessable()->assertJsonValidationErrors('meal_status');

        $processingResponse = $this->withToken($token)->postJson('/api/ChangeMealStatus', [
            'order_id' => $orderId,
            'meal_status' => 'Processing',
        ])->assertOk();
        $this->assertSame(1, $processingResponse->json());
        $this->assertDatabaseHas('monthly_statements', [
            'tenant_id' => $member->tenant_id,
            'token_no' => $member->token_no,
            'year' => $year,
            'month' => $month,
            'total_lunch' => 0,
            'total_cost' => 0,
        ]);

        $completedResponse = $this->withToken($token)->postJson('/api/ChangeMealStatus', [
            'order_id' => $orderId,
            'meal_status' => 'Completed',
        ])->assertOk();
        $this->assertSame(1, $completedResponse->json());

        $this->assertDatabaseHas('monthly_statements', [
            'tenant_id' => $member->tenant_id,
            'token_no' => $member->token_no,
            'year' => $year,
            'month' => $month,
            'total_lunch' => 1,
            'total_cost' => 100,
        ]);

        $pendingResponse = $this->withToken($token)->postJson('/api/ChangeMealStatus', [
            'order_id' => $orderId,
            'meal_status' => 'Pending',
        ])->assertUnprocessable()->assertJsonValidationErrors('meal_status');

        $this->assertDatabaseHas('order_meals', ['id' => $orderId, 'status' => 'Completed']);
        $this->assertDatabaseHas('monthly_statements', [
            'tenant_id' => $member->tenant_id,
            'token_no' => $member->token_no,
            'year' => $year,
            'month' => $month,
            'total_lunch' => 1,
            'total_cost' => 100,
        ]);
    }

    public function test_meal_rate_bangla_labels_are_optional_and_blank_values_persist_safely(): void
    {
        $admin = $this->createUser('admin', 'optional-meal-rate');
        $tenant = Tenant::findOrFail($admin->tenant_id);
        app(TenantContext::class)->set($tenant);
        $mealRate = MealRate::create([
            'lunch_expiry_time' => '10:00',
            'dinner_expiry_time' => '17:00',
            'lunch_rate' => 10,
            'lunch_rate_bangla' => '১০',
            'dinner_rate' => 20,
            'dinner_rate_bangla' => '২০',
            'total_rate' => 30,
        ]);
        $token = $admin->createToken('meal-rate-test', ['admin'])->plainTextToken;

        $response = $this->withHeaders([
            'X-Tenant-Slug' => $tenant->slug,
            'Authorization' => 'Bearer '.$token,
        ])->postJson('/api/ChangeMealRate', [
            'id' => $mealRate->id,
            'lunch_expiry_time' => '10:30',
            'dinner_expiry_time' => '17:30',
            'lunch_rate' => 0,
            'lunch_rate_bangla' => '',
            'dinner_rate' => 25,
            'dinner_rate_bangla' => null,
        ])->assertOk();

        $this->assertSame(1, $response->json());
        $this->assertDatabaseHas('meal_rates', [
            'id' => $mealRate->id,
            'lunch_rate' => 0,
            'lunch_rate_bangla' => '',
            'dinner_rate' => 25,
            'dinner_rate_bangla' => '',
            'total_rate' => 25,
        ]);
    }

    private function assertStatementTotals(
        int $tokenNo,
        int $year,
        string $month,
        float $totalPayment,
        float $give,
        float $take
    ): void {
        $statement = MonthlyStatement::where([
            'token_no' => $tokenNo,
            'year' => $year,
            'month' => $month,
        ])->first();
        $this->assertNotNull($statement);
        $this->assertEquals($totalPayment, (float) $statement->total_payment);
        $this->assertEquals($give, (float) $statement->give);
        $this->assertEquals($take, (float) $statement->take);
    }

    private function createMemberOrderFixture(string $suffix, int $lunch, int $dinner): array
    {
        $tenant = Tenant::query()->firstOrFail();
        app(TenantContext::class)->set($tenant);
        $user = $this->createUser('user', $suffix);
        $plan = SubscriptionPlan::create([
            'name' => ucfirst($suffix).' Plan',
            'slug' => $suffix.'-plan',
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
        MealRate::create([
            'lunch_expiry_time' => '12:00',
            'dinner_expiry_time' => '18:00',
            'lunch_rate' => 100,
            'lunch_rate_bangla' => '১০০',
            'dinner_rate' => 100,
            'dinner_rate_bangla' => '১০০',
            'total_rate' => 200,
        ]);

        $mealDate = now('Asia/Dhaka')->addDay()->toDateString();
        $orderId = DB::table('order_meals')->insertGetId([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'token_no' => $user->token_no,
            'lunch' => $lunch,
            'lunch_amount' => $lunch * 100,
            'dinner' => $dinner,
            'dinner_amount' => $dinner * 100,
            'total_meal' => $lunch + $dinner,
            'delivery_charge' => 0,
            'total_amount' => ($lunch + $dinner) * 100,
            'is_parcel' => 'No',
            'status' => 'Pending',
            'meal_given_date' => $mealDate,
            'created_at' => now('Asia/Dhaka'),
            'updated_at' => now('Asia/Dhaka'),
        ]);

        return [
            $user,
            $user->createToken($suffix.'-test', ['user'])->plainTextToken,
            $orderId,
            $mealDate,
        ];
    }

    private function createUser(string $role, string $suffix = 'account'): User
    {
        return User::create([
            'name' => ucfirst($suffix),
            'username' => $suffix.'-'.$role,
            'email' => $suffix.'-'.$role.'@example.test',
            'phone' => random_int(1000000000, 9999999999),
            'token_no' => random_int(111111, 999999),
            'role' => $role,
            'status' => 'active',
            'password' => Hash::make('correct-password'),
        ]);
    }

    private function createPlatformAdmin(): User
    {
        app(TenantContext::class)->clear();

        return User::create([
            'tenant_id' => null,
            'name' => 'Platform Admin',
            'username' => 'platform-admin-'.$this->name(),
            'email' => 'platform-admin-'.$this->name().'@example.test',
            'phone' => random_int(1000000000, 9999999999),
            'token_no' => random_int(111111, 999999),
            'role' => 'platform_admin',
            'status' => 'active',
            'password' => Hash::make('correct-password'),
        ]);
    }

    private function assertConstraintViolation(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected a database constraint violation.');
        } catch (QueryException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
    }
}
