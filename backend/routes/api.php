<?php

use App\Http\Controllers\AdminProfileController;
use App\Http\Controllers\DailyBazarCostController;
use App\Http\Controllers\DailyMealItemController;
use App\Http\Controllers\DeliveryManagementController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DayWiseMealController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\MemberAssistantController;
use App\Http\Controllers\MemberPaymentDiagnosticController;
use App\Http\Controllers\MemberReportController;
use App\Http\Controllers\PlatformAdminAssistantController;
use App\Http\Controllers\PlatformAdminNotificationController;
use App\Http\Controllers\PlatformIntegrationSettingsController;
use App\Http\Controllers\TenantAdminAssistantController;
use App\Http\Controllers\TenantAdminAssistantActionController;
use App\Http\Controllers\TenantAdminPaymentDiagnosticController;
use App\Http\Controllers\TenantAdminReportController;
use App\Http\Controllers\MealRateController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\MemberRegistrationController;
use App\Http\Controllers\MonthlyStatementController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrderMealController;
use App\Http\Controllers\PasswordController;
use App\Http\Controllers\PaymentDetailsController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PlatformAdminController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\PublicTenantController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\SslCommerzPaymentController;
use App\Http\Controllers\SupportMessageController;
use App\Http\Controllers\TenantRegistrationController;
use App\Http\Controllers\TenantFaqController;
use App\Http\Controllers\TenantSignupVerificationController;
use App\Http\Controllers\TwoFactorAuthenticationController;
use App\Http\Middleware\ApplyPlatformBroadcastSettings;
use App\Services\PusherConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:auth-login')->group(function () {
    Route::post('/login/tenant-options', [LoginController::class, 'tenantOptions']);
    Route::post('/login', [LoginController::class, 'onLogin']);
    Route::post('/admin_login', [LoginController::class, 'AdminLogin']);
    Route::post('/platform/login', [LoginController::class, 'PlatformLogin']);
    Route::post('/tenant/register', TenantRegistrationController::class);
});
Route::middleware('throttle:10,1')->prefix('tenant/register')->group(function () {
    Route::post('/send-otp', [TenantSignupVerificationController::class, 'send']);
    Route::post('/resend-otp', [TenantSignupVerificationController::class, 'send']);
    Route::post('/verify-otp', [TenantSignupVerificationController::class, 'verify']);
});
Route::middleware('throttle:60,1')->get('/public/tenants', [PublicTenantController::class, 'index']);
Route::middleware('throttle:60,1')
    ->get('/push/vapid-public-key', [PushSubscriptionController::class, 'vapidPublicKey']);
Route::middleware('throttle:60,1')->get('/broadcasting/config', function (PusherConfiguration $configuration) {
    return response()
        ->json($configuration->publicClientConfiguration())
        ->header('Cache-Control', 'no-store');
});
Route::middleware('throttle:10,1')->prefix('member/register')->group(function () {
    Route::post('/send-otp', [MemberRegistrationController::class, 'sendVerificationCode']);
    Route::post('/resend-otp', [MemberRegistrationController::class, 'sendVerificationCode']);
    Route::post('/verify-otp', [MemberRegistrationController::class, 'verifyEmail']);
    Route::post('/', [MemberRegistrationController::class, 'register']);
});

Route::middleware(['auth:sanctum', 'role:platform_admin'])->prefix('platform')->group(function () {
    Route::get('/notifications', [PlatformAdminNotificationController::class, 'index']);
    Route::get('/notifications/sent', [PlatformAdminNotificationController::class, 'sent']);
    Route::patch('/notifications/sent/{groupId}', [PlatformAdminNotificationController::class, 'updateSent']);
    Route::delete('/notifications/sent/{groupId}', [PlatformAdminNotificationController::class, 'deleteSent']);
    Route::post('/notifications/{notificationId}/read', [PlatformAdminNotificationController::class, 'markRead'])
        ->middleware('throttle:30,1');
    Route::post('/assistant/message', [PlatformAdminAssistantController::class, 'message'])
        ->middleware('throttle:10,1');
    Route::get('/settings/assistant-webhook', [PlatformIntegrationSettingsController::class, 'show']);
    Route::put('/settings/assistant-webhook', [PlatformIntegrationSettingsController::class, 'update'])
        ->middleware('throttle:10,1');
    Route::post('/settings/assistant-webhook/test', [PlatformIntegrationSettingsController::class, 'testWebhook'])
        ->middleware('throttle:5,1');
    Route::get('/settings/pusher', [PlatformIntegrationSettingsController::class, 'showPusher']);
    Route::put('/settings/pusher', [PlatformIntegrationSettingsController::class, 'updatePusher'])
        ->middleware('throttle:10,1');
    Route::get('/assistant/notice-tenants', [PlatformAdminAssistantController::class, 'noticeTenants']);
    Route::get('/assistant/status-tenants', [PlatformAdminAssistantController::class, 'statusTenants']);
    Route::post('/assistant/notices/drafts', [PlatformAdminAssistantController::class, 'createNoticeDraft'])
        ->middleware('throttle:10,1');
    Route::post('/assistant/notices/drafts/{draftId}/confirm', [PlatformAdminAssistantController::class, 'confirmNotice'])
        ->middleware('throttle:10,1');
    Route::post('/assistant/tenant-status/drafts', [PlatformAdminAssistantController::class, 'createTenantStatusDraft'])
        ->middleware('throttle:10,1');
    Route::post('/assistant/tenant-status/drafts/{draftId}/confirm', [PlatformAdminAssistantController::class, 'confirmTenantStatus'])
        ->middleware('throttle:10,1');

    Route::post('/push/subscription/status', [PushSubscriptionController::class, 'status'])->middleware('throttle:60,1');
    Route::post('/push/subscription', [PushSubscriptionController::class, 'subscribe'])->middleware('throttle:20,1');
    Route::delete('/push/subscription', [PushSubscriptionController::class, 'unsubscribe'])->middleware('throttle:20,1');
    Route::get('/tenants', [PlatformAdminController::class, 'tenants']);
    Route::post('/tenants', [PlatformAdminController::class, 'createTenant']);
    Route::get('/tenants/{tenant}', [PlatformAdminController::class, 'showTenant']);
    Route::patch('/tenants/{tenant}', [PlatformAdminController::class, 'updateTenant']);
    Route::delete('/tenants/{tenant}', [PlatformAdminController::class, 'deleteTenant']);
    Route::get('/tenants/{tenant}/users', [PlatformAdminController::class, 'users']);
    Route::get('/tenants/{tenant}/impersonations', [PlatformAdminController::class, 'impersonations']);
    Route::post('/tenants/{tenant}/users', [PlatformAdminController::class, 'createUser']);
    Route::patch('/tenants/{tenant}/users/{userId}', [PlatformAdminController::class, 'updateUser']);
    Route::delete('/tenants/{tenant}/users/{userId}', [PlatformAdminController::class, 'deleteUser']);
    Route::post('/tenants/{tenant}/users/{userId}/password-reset', [PlatformAdminController::class, 'sendUserPasswordReset'])
        ->middleware('throttle:password-reset');
    Route::post('/impersonations', [PlatformAdminController::class, 'startImpersonation'])->middleware('throttle:10,1');
    Route::post('/impersonations/{impersonation}/end', [PlatformAdminController::class, 'endImpersonation']);
    Route::get('/payments', [PlatformAdminController::class, 'payments']);
    Route::get('/support/unread-count', [SupportMessageController::class, 'platformUnreadCount']);
    Route::middleware(ApplyPlatformBroadcastSettings::class)->group(function () {
        Route::get('/support/conversations', [SupportMessageController::class, 'platformIndex']);
        Route::get('/support/conversations/{conversationId}', [SupportMessageController::class, 'platformShow']);
        Route::post('/support/conversations/{conversationId}/read', [SupportMessageController::class, 'platformMarkRead'])
            ->middleware('throttle:60,1');
        Route::post('/support/conversations/{conversationId}/messages', [SupportMessageController::class, 'platformReply']);
        Route::patch('/support/conversations/{conversationId}/messages/{messageId}', [SupportMessageController::class, 'platformUpdateMessage']);
        Route::delete('/support/conversations/{conversationId}/messages', [SupportMessageController::class, 'platformDeleteMessages']);
        Route::post('/support/conversations/{conversationId}/typing', [SupportMessageController::class, 'platformTyping'])
            ->middleware('throttle:60,1');
    });
    Route::get('/plans', [PlatformAdminController::class, 'plans']);
    Route::post('/plans', [PlatformAdminController::class, 'savePlan']);
    Route::put('/plans/{plan}', [PlatformAdminController::class, 'savePlan']);
    Route::delete('/plans/{plan}', [PlatformAdminController::class, 'deletePlan']);
});
Route::middleware('auth:sanctum')->post('/impersonations/{impersonation}/end', [PlatformAdminController::class, 'endImpersonation']);

Route::middleware('throttle:password-reset')->group(function () {
    Route::post('/EmailVerification', [PasswordController::class, 'EmailVerification']);
    Route::post('/GetOTPExpiration', [PasswordController::class, 'GetOTPExpiration']);
    Route::post('/OTPVerification', [PasswordController::class, 'OTPVerification']);
    Route::post('/ResetPassword', [PasswordController::class, 'ResetPassword']);
});

Route::get('/GetPublicProfileInfo', [AdminProfileController::class, 'GetPublicProfileInfo']);
Route::get('/GetDailyMealItem', [DailyMealItemController::class, 'GetDayWiseMealItem']);
Route::get('/GetMealRate', [MealRateController::class, 'GetMealRate']);

Route::middleware(['auth:sanctum', 'tenant.member', 'tenant.subscribed', 'role:user', 'owned.api'])->group(function () {
    Route::get('/user', fn (Request $request) => $request->user());
    Route::post('/user/assistant/message', [MemberAssistantController::class, 'message'])
        ->middleware('throttle:10,1');
    Route::post('/user/assistant/report', [MemberReportController::class, 'generate'])
        ->middleware('throttle:20,1');
    Route::get('/user/assistant/payments', [MemberPaymentDiagnosticController::class, 'index']);
    Route::post('/user/assistant/payment-diagnose', [MemberPaymentDiagnosticController::class, 'diagnose'])
        ->middleware('throttle:20,1');
    Route::get('/delivery/config', [DeliveryManagementController::class, 'config']);

    Route::post('/member/payment/checkout', [SslCommerzPaymentController::class, 'checkoutMember'])
        ->middleware('throttle:10,1');
    Route::get('/PaymentDetailsByUser/{token_no}', [PaymentDetailsController::class, 'PaymentDetailsByUser']);
    Route::post('/PaymentDetailsFilterByDate', [PaymentDetailsController::class, 'PaymentDetailsFilterByDate']);

    Route::get('/CountDashboardSummary/{user_id}', [DashboardController::class, 'CountDashboardSummary']);
    Route::get('/LastFivePaymentDetails/{token_no}', [DashboardController::class, 'LastFivePaymentDetails']);
    Route::get('/LastFiveMonthsStatements/{token_no}', [DashboardController::class, 'LastFiveMonthsStatements']);
    Route::get('/LastSevenDaysMealReport/{user_id}', [DashboardController::class, 'LastSevenDaysMealReport']);
    Route::get('/user/support/unread-count', [SupportMessageController::class, 'memberUnreadCount']);

    Route::get('/GetTodayOrderInfo/{user_id}/{token_no}', [OrderMealController::class, 'GetTodayOrderInfo']);
    Route::post('/OrderDailyMeal', [OrderMealController::class, 'OrderDailyMeal']);
    Route::post('/ChangeOrderedMeal', [OrderMealController::class, 'ChangeOrderedMeal']);

    Route::get('/GetYearsAndMonths', [MonthlyStatementController::class, 'GetYearsAndMonths']);
    Route::get('/GetAllMonthlyStatement/{token_no}', [MonthlyStatementController::class, 'GetAllMonthlyStatement']);
    Route::post('/GetMonthlyStatementByKey', [MonthlyStatementController::class, 'GetMonthlyStatementByKey']);

    Route::get('/GetAllMealByUser/{user_id}', [DayWiseMealController::class, 'GetAllMealByUser']);
    Route::post('/GetMealFilterByDate', [DayWiseMealController::class, 'GetMealFilterByDate']);

    Route::post('/UpdateProfile', [ProfileController::class, 'UpdateProfile']);
});

Route::middleware(['auth:sanctum', 'tenant.member', 'role:user'])
    ->prefix('user/security/two-factor')
    ->group(function () {
        Route::get('/', [TwoFactorAuthenticationController::class, 'status']);
        Route::post('/setup', [TwoFactorAuthenticationController::class, 'setup'])->middleware('throttle:5,1');
        Route::post('/confirm', [TwoFactorAuthenticationController::class, 'confirm'])->middleware('throttle:10,1');
        Route::post('/disable', [TwoFactorAuthenticationController::class, 'disable'])->middleware('throttle:10,1');
    });

Route::middleware(['auth:sanctum', 'tenant.member', 'role:user'])->prefix('push/subscription')->group(function () {
    Route::post('/status', [PushSubscriptionController::class, 'status'])->middleware('throttle:60,1');
    Route::post('/', [PushSubscriptionController::class, 'subscribe'])->middleware('throttle:20,1');
    Route::delete('/', [PushSubscriptionController::class, 'unsubscribe'])->middleware('throttle:20,1');
});

Route::middleware(['auth:sanctum', 'tenant.member', 'owned.api'])->group(function () {
    Route::post('/logout', function (Request $request) {
        $request->user()->currentAccessToken()?->delete();

        return 1;
    });
    Route::post('/ChangePassword', [PasswordController::class, 'ChangePassword']);
    Route::get('/GetUserProfile/{id}', [ProfileController::class, 'GetUserProfile']);
    Route::post('/AdminOrderDailyMeal', [OrderMealController::class, 'OrderDailyMeal']);
    Route::post('/AdminChangeOrderedMeal', [OrderMealController::class, 'ChangeOrderedMeal']);
    Route::get('/DeleteTodayOrderedMeal/{order_id}', [OrderMealController::class, 'DeleteTodayOrderedMeal']);
    Route::get('/RestoreTodayOrderedMeal/{order_id}', [OrderMealController::class, 'RestoreTodayOrderedMeal']);
    Route::get('/GetMealByOrderId/{order_id}', [DayWiseMealController::class, 'GetMealByOrderId']);
    Route::post('/SendMessage', [NotificationController::class, 'InsertNotification']);
    Route::get('/GetNotificationDetail/{notificationId}', [NotificationController::class, 'GetNotificationDetail']);
    Route::get('/GetAdminNotificationByUser/{user_id}', [NotificationController::class, 'GetAdminNotificationByUser']);
    Route::get('/GetSelfCreatedNotification/{user_id}', [NotificationController::class, 'GetSelfCreatedNotification']);
    Route::get('/CountLastestNotification/{user_id}', [NotificationController::class, 'CountLastestNotification']);
    Route::get('/SetUnreadStatus/{user_id}', [NotificationController::class, 'SetUnreadStatus']);
    Route::get('/SetReadStatus/{user_id}/{notification_id}', [NotificationController::class, 'SetReadStatus']);
});

Route::middleware(['auth:sanctum', 'tenant.member', 'role:user', 'owned.api'])->group(function () {
    Route::patch('/user/notifications/{notificationId}', [NotificationController::class, 'editOwnNotification']);
    Route::delete('/user/notifications/{notificationId}', [NotificationController::class, 'deleteOwnNotification']);
});

// one list: a second ->middleware() call would replace the first and leave these routes without a signed-in user
Route::middleware(['auth:sanctum', 'tenant.member', 'tenant.subscribed', 'role:user', 'owned.api', ApplyPlatformBroadcastSettings::class])
    ->prefix('user/support/conversations')
    ->group(function () {
        Route::get('/', [SupportMessageController::class, 'memberIndex']);
        Route::post('/', [SupportMessageController::class, 'memberCreate'])->middleware('throttle:10,1');
        Route::get('/{conversationId}', [SupportMessageController::class, 'memberShow']);
        Route::post('/{conversationId}/read', [SupportMessageController::class, 'memberMarkRead'])
            ->middleware('throttle:60,1');
        Route::post('/{conversationId}/messages', [SupportMessageController::class, 'memberReply'])
            ->middleware('throttle:30,1');
        Route::patch('/{conversationId}/messages/{messageId}', [SupportMessageController::class, 'memberUpdateMessage']);
        Route::delete('/{conversationId}/messages', [SupportMessageController::class, 'memberDeleteMessages']);
        Route::post('/{conversationId}/typing', [SupportMessageController::class, 'memberTyping'])
            ->middleware('throttle:60,1');
    });

Route::middleware(['auth:sanctum', 'tenant.member', 'role:admin'])->prefix('tenant')->group(function () {
    Route::post('/push/subscription/status', [PushSubscriptionController::class, 'status'])->middleware('throttle:60,1');
    Route::post('/push/subscription', [PushSubscriptionController::class, 'subscribe'])->middleware('throttle:20,1');
    Route::delete('/push/subscription', [PushSubscriptionController::class, 'unsubscribe'])->middleware('throttle:20,1');
    Route::get('/plans', [SubscriptionController::class, 'plans']);
    Route::get('/subscription', [SubscriptionController::class, 'current']);
    Route::post('/subscription/checkout', [SubscriptionController::class, 'checkout'])->middleware('throttle:10,1');
    Route::get('/support/unread-count', [SupportMessageController::class, 'tenantUnreadCounts']);
    Route::middleware(ApplyPlatformBroadcastSettings::class)->group(function () {
        Route::get('/support/conversations', [SupportMessageController::class, 'tenantIndex']);
        Route::post('/support/conversations', [SupportMessageController::class, 'create']);
        Route::get('/support/conversations/{conversationId}', [SupportMessageController::class, 'tenantShow']);
        Route::post('/support/conversations/{conversationId}/read', [SupportMessageController::class, 'tenantMarkRead'])
            ->middleware('throttle:60,1');
        Route::post('/support/conversations/{conversationId}/messages', [SupportMessageController::class, 'tenantReply']);
        Route::patch('/support/conversations/{conversationId}/messages/{messageId}', [SupportMessageController::class, 'tenantUpdateMessage']);
        Route::delete('/support/conversations/{conversationId}/messages', [SupportMessageController::class, 'tenantDeleteMessages']);
        Route::post('/support/conversations/{conversationId}/typing', [SupportMessageController::class, 'tenantTyping'])
            ->middleware('throttle:60,1');
        Route::get('/member-conversations', [SupportMessageController::class, 'memberAdminIndex']);
        Route::get('/member-conversations/{conversationId}', [SupportMessageController::class, 'memberAdminShow']);
        Route::post('/member-conversations/{conversationId}/read', [SupportMessageController::class, 'memberAdminMarkRead'])
            ->middleware('throttle:60,1');
        Route::post('/member-conversations/{conversationId}/messages', [SupportMessageController::class, 'memberAdminReply'])
            ->middleware('throttle:30,1');
        Route::patch('/member-conversations/{conversationId}/messages/{messageId}', [SupportMessageController::class, 'memberAdminUpdateMessage']);
        Route::delete('/member-conversations/{conversationId}/messages', [SupportMessageController::class, 'memberAdminDeleteMessages']);
        Route::post('/member-conversations/{conversationId}/typing', [SupportMessageController::class, 'memberAdminTyping'])
            ->middleware('throttle:60,1');
    });
});

Route::middleware(['auth:sanctum', 'tenant.member', 'tenant.subscribed', 'role:admin'])->group(function () {
    Route::get('/tenant/meal-menus', [DailyMealItemController::class, 'index']);
    Route::post('/tenant/meal-menus', [DailyMealItemController::class, 'store']);
    Route::put('/tenant/meal-menus/{mealMenu}', [DailyMealItemController::class, 'update']);
    Route::delete('/tenant/meal-menus/{mealMenu}', [DailyMealItemController::class, 'destroy']);

    Route::post('/tenant/assistant/message', [TenantAdminAssistantController::class, 'message'])
        ->middleware('throttle:10,1');
    Route::get('/tenant/assistant/members', [TenantAdminAssistantController::class, 'members'])
        ->middleware('throttle:30,1');
    Route::post('/tenant/assistant/members/status-drafts', [TenantAdminAssistantActionController::class, 'createMemberStatusDraft'])
        ->middleware('throttle:10,1');
    Route::post('/tenant/assistant/members/status-drafts/{draftId}/confirm', [TenantAdminAssistantActionController::class, 'confirmMemberStatus'])
        ->middleware('throttle:10,1');
    Route::post('/tenant/assistant/meal-settings/drafts', [TenantAdminAssistantActionController::class, 'createMealSettingsDraft'])
        ->middleware('throttle:10,1');
    Route::post('/tenant/assistant/meal-settings/drafts/{draftId}/confirm', [TenantAdminAssistantActionController::class, 'confirmMealSettings'])
        ->middleware('throttle:10,1');
    Route::post('/tenant/assistant/delivery/drafts', [TenantAdminAssistantActionController::class, 'createDeliveryManagementDraft'])
        ->middleware('throttle:10,1');
    Route::post('/tenant/assistant/delivery/drafts/{draftId}/confirm', [TenantAdminAssistantActionController::class, 'confirmDeliveryManagement'])
        ->middleware('throttle:10,1');
    Route::post('/tenant/assistant/announcements/drafts', [TenantAdminAssistantActionController::class, 'createAnnouncementDraft'])
        ->middleware('throttle:10,1');
    Route::post('/tenant/assistant/announcements/drafts/{draftId}/confirm', [TenantAdminAssistantActionController::class, 'confirmAnnouncement'])
        ->middleware('throttle:10,1');
    Route::post('/tenant/assistant/platform-notices/drafts', [TenantAdminAssistantActionController::class, 'createPlatformNoticeDraft'])
        ->middleware('throttle:10,1');
    Route::post('/tenant/assistant/platform-notices/drafts/{draftId}/confirm', [TenantAdminAssistantActionController::class, 'confirmPlatformNotice'])
        ->middleware('throttle:10,1');
    Route::post('/tenant/assistant/bazar-costs/drafts', [TenantAdminAssistantActionController::class, 'createBazarCostDraft'])
        ->middleware('throttle:10,1');
    Route::post('/tenant/assistant/bazar-costs/drafts/{draftId}/confirm', [TenantAdminAssistantActionController::class, 'confirmBazarCost'])
        ->middleware('throttle:10,1');
    Route::post('/tenant/assistant/report', [TenantAdminReportController::class, 'generate'])
        ->middleware('throttle:20,1');
    Route::get('/tenant/assistant/payments', [TenantAdminPaymentDiagnosticController::class, 'index']);
    Route::post('/tenant/assistant/payment-diagnose', [TenantAdminPaymentDiagnosticController::class, 'diagnose'])
        ->middleware('throttle:20,1');

    Route::get('/tenant/faqs', [TenantFaqController::class, 'index']);
    Route::post('/tenant/faqs', [TenantFaqController::class, 'store'])->middleware('throttle:20,1');
    Route::put('/tenant/faqs/{faqId}', [TenantFaqController::class, 'update'])->middleware('throttle:20,1');
    Route::delete('/tenant/faqs/{faqId}', [TenantFaqController::class, 'destroy'])->middleware('throttle:20,1');

    Route::get('/delivery/management', [DeliveryManagementController::class, 'management']);
    Route::put('/delivery/settings', [DeliveryManagementController::class, 'updateSettings']);
    Route::post('/delivery/partners', [DeliveryManagementController::class, 'storePartner']);
    Route::put('/delivery/partners/{partner}', [DeliveryManagementController::class, 'updatePartner']);

    Route::get('/GetProfileInfo', [AdminProfileController::class, 'GetProfileInfo']);
    Route::get('/AdminDashboardSummary', [DashboardController::class, 'AdminDashboardSummary']);

    Route::post('/AddPayment', [PaymentDetailsController::class, 'AddPayment']);
    Route::post('/EditPayment', [PaymentDetailsController::class, 'EditPayment']);
    Route::delete('/DeletePayment/{payment_id}', [PaymentDetailsController::class, 'DeletePayment']);
    Route::get('/GetAllPayments', [PaymentDetailsController::class, 'GetAllPayments']);
    Route::post('/GetAllPaymentByDate', [PaymentDetailsController::class, 'GetAllPaymentByDate']);
    Route::get('/GetPaymentById/{payment_id}', [PaymentDetailsController::class, 'GetPaymentById']);

    Route::get('/GetAllBazarCost', [DailyBazarCostController::class, 'GetAllBazarCost']);
    Route::post('/GetBazarCostByDate', [DailyBazarCostController::class, 'GetBazarCostByDate']);
    Route::get('/GetBazarCostById/{cost_id}', [DailyBazarCostController::class, 'GetBazarCostById']);
    Route::post('/AddDailyBazarCost', [DailyBazarCostController::class, 'AddDailyBazarCost']);
    Route::post('/EditDailyBazarCost', [DailyBazarCostController::class, 'EditDailyBazarCost']);
    Route::get('/DeleteDailyBazarCost/{cost_id}', [DailyBazarCostController::class, 'DeleteDailyBazarCost']);

    Route::get('/all_members', [MemberController::class, 'AllMembers']);
    Route::post('/add_member', [MemberController::class, 'AddNewMember']);
    Route::get('/view_member_by_id/{user_id}', [MemberController::class, 'ViewMemberById']);
    Route::post('/edit_member', [MemberController::class, 'EditMember']);
    Route::get('/delete_member/{user_id}', [MemberController::class, 'DeleteMember']);

    Route::post('/UpdateAdminProfile', [AdminProfileController::class, 'UpdateAdminProfile']);
    Route::get('/DayWiseMealItemById/{id}', [DailyMealItemController::class, 'DayWiseMealItemById']);
    Route::post('/EditDayWiseMealItem', [DailyMealItemController::class, 'EditDayWiseMealItem']);
    Route::post('/ChangeMealRate', [MealRateController::class, 'ChangeMealRate']);

    Route::get('/GetTodayAllOrderInfo', [OrderMealController::class, 'GetTodayAllOrderInfo']);
    Route::get('/GetTodayOrderInfoByOrderId/{order_id}', [OrderMealController::class, 'GetTodayOrderInfoByOrderId']);
    Route::post('/ChangeMealStatus', [OrderMealController::class, 'ChangeMealStatus']);

    Route::get('/GetAllMealDetails', [DayWiseMealController::class, 'GetAllMealDetails']);
    Route::post('/GetMealByFilter', [DayWiseMealController::class, 'GetMealByFilter']);

    Route::post('/SendEmailNotification', [NotificationController::class, 'SendEmailNotification'])->middleware('throttle:10,1');
    Route::get('/GetAllNotificationForAdmin/{author_id}', [NotificationController::class, 'GetAllNotificationForAdmin']);
    Route::delete('/tenant/notifications/inbox/{notificationId}', [NotificationController::class, 'deleteAdminInboxNotification']);
    Route::post('/EditNotification', [NotificationController::class, 'EditNotification']);
    Route::get('/DeleteNotification/{notify_id}', [NotificationController::class, 'DeleteNotification']);
    Route::delete('/DeleteNotification/{notify_id}', [NotificationController::class, 'DeleteNotification']);
    Route::get('/GetNotification/{notify_id}', [NotificationController::class, 'GetNotification']);
});

Route::fallback(fn () => abort(404));
