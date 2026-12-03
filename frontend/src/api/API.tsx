import { API_BASE_URL } from '../lib/api-base-url';

class API {
	static baseURL = API_BASE_URL;
	static login   = this.baseURL + "login";
	static verifyEmail   = this.baseURL + "EmailVerification";
	static GetOTPExpiration   = this.baseURL + "GetOTPExpiration";
	static OTPVerification   = this.baseURL + "OTPVerification";
	static ResetPassword   = this.baseURL + "ResetPassword";
	static ChangePassword   = this.baseURL + "ChangePassword";
	static TwoFactorStatus = this.baseURL + "user/security/two-factor";
	static TwoFactorSetup = this.baseURL + "user/security/two-factor/setup";
	static TwoFactorConfirm = this.baseURL + "user/security/two-factor/confirm";
	static TwoFactorDisable = this.baseURL + "user/security/two-factor/disable";
	static AssistantMessage = this.baseURL + "user/assistant/message";
	static AssistantReport = this.baseURL + "user/assistant/report";
	static AssistantPayments = this.baseURL + "user/assistant/payments";
	static AssistantPaymentDiagnose = this.baseURL + "user/assistant/payment-diagnose";
	static TenantAssistantMessage = this.baseURL + "tenant/assistant/message";
	static TenantAssistantMembers = this.baseURL + "tenant/assistant/members";
	static TenantAssistantMemberStatusDraft = this.baseURL + "tenant/assistant/members/status-drafts";
	static TenantAssistantMealSettingsDraft = this.baseURL + "tenant/assistant/meal-settings/drafts";
	static TenantAssistantDeliveryDraft = this.baseURL + "tenant/assistant/delivery/drafts";
	static TenantAssistantReport = this.baseURL + "tenant/assistant/report";
	static TenantAssistantPayments = this.baseURL + "tenant/assistant/payments";
	static TenantAssistantPaymentDiagnose = this.baseURL + "tenant/assistant/payment-diagnose";
	static TenantAssistantAnnouncementDraft = this.baseURL + "tenant/assistant/announcements/drafts";
	static TenantAssistantPlatformNoticeDraft = this.baseURL + "tenant/assistant/platform-notices/drafts";
	static TenantAssistantBazarCostDraft = this.baseURL + "tenant/assistant/bazar-costs/drafts";
	static PlatformAssistantMessage = this.baseURL + "platform/assistant/message";
	static PlatformNotifications = this.baseURL + "platform/notifications";
	static PlatformNotificationRead = this.baseURL + "platform/notifications/";
	static PlatformAssistantNoticeTenants = this.baseURL + "platform/assistant/notice-tenants";
	static PlatformAssistantStatusTenants = this.baseURL + "platform/assistant/status-tenants";
	static PlatformAssistantNoticeDraft = this.baseURL + "platform/assistant/notices/drafts";
	static PlatformAssistantTenantStatusDraft = this.baseURL + "platform/assistant/tenant-status/drafts";
	static MemberSupportConversations = this.baseURL + "user/support/conversations";
	static MemberSupportUnreadCount = this.baseURL + "user/support/unread-count";
	static TenantMemberConversations = this.baseURL + "tenant/member-conversations";
	static Logout   = this.baseURL + "logout";
	static GetUserProfile   = this.baseURL + "GetUserProfile";
	static GetShopName   = this.baseURL + "GetPublicProfileInfo";
	static GetShopLogo   = this.baseURL + "GetPublicProfileInfo";
	static UpdateProfile   = this.baseURL + "UpdateProfile";
	static GetDailyMealItem   = this.baseURL + "GetDailyMealItem";
	static SendMessage   = this.baseURL + "SendMessage";
	static CountLastest  = this.baseURL + "CountLastestNotification";
	static SetUnreadStatus  = this.baseURL + "SetUnreadStatus";
	static GetAdminNotification  = this.baseURL + "GetAdminNotificationByUser";
	static GetSelfNotification  = this.baseURL + "GetSelfCreatedNotification";
	static SetReadStatus  = this.baseURL + "SetReadStatus";
	static GetNotificationDetail = this.baseURL + "GetNotificationDetail/";
	static OrderDailyMeal  = this.baseURL + "OrderDailyMeal";
	static GetTodayOrderInfo  = this.baseURL + "GetTodayOrderInfo";
	static ChangeOrderedMeal  = this.baseURL + "ChangeOrderedMeal";
	static DeleteTodayOrder  = this.baseURL + "DeleteTodayOrderedMeal/";
	static RestoreTodayOrder  = this.baseURL + "RestoreTodayOrderedMeal/";
	static GetAllMealByUser  = this.baseURL + "GetAllMealByUser/";
	static PaymentDetailsByUser  = this.baseURL + "PaymentDetailsByUser/";
	static StartMemberPayment = this.baseURL + "member/payment/checkout";
	static PaymentDetailsFilterByDate  = this.baseURL + "PaymentDetailsFilterByDate";
	static GetMealFilterByDate  = this.baseURL + "GetMealFilterByDate/";
	static CountDashboardSummary  = this.baseURL + "CountDashboardSummary/";
	static LastFivePaymentDetails  = this.baseURL + "LastFivePaymentDetails/";
	static LastFiveMonthsStatements  = this.baseURL + "LastFiveMonthsStatements/";
	static LastSevenDaysMealReport  = this.baseURL + "LastSevenDaysMealReport/";
	static GetYearsAndMonths  = this.baseURL + "GetYearsAndMonths";
	static GetMonthlyStatementByKey  = this.baseURL + "GetMonthlyStatementByKey";
	static GetAllMonthlyStatement  = this.baseURL + "GetAllMonthlyStatement/";
    static GetMealRate   = this.baseURL + "GetMealRate";
    static GetDeliveryConfig = this.baseURL + "delivery/config";
    static GetDeliveryManagement = this.baseURL + "delivery/management";



	
}
export default API;