<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BookingController;
use App\Http\Controllers\Api\V1\BookingSettingsController;
use App\Http\Controllers\Api\V1\CustomerPortalController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DemoPaymentController;
use App\Http\Controllers\Api\V1\DirectoryController;
use App\Http\Controllers\Api\V1\DisputeController;
use App\Http\Controllers\Api\V1\LocationController;
use App\Http\Controllers\Api\V1\LocationScheduleController;
use App\Http\Controllers\Api\V1\ManagePaymentController;
use App\Http\Controllers\Api\V1\OrganizationChatController;
use App\Http\Controllers\Api\V1\OrganizationIconController;
use App\Http\Controllers\Api\V1\OrganizationPageController;
use App\Http\Controllers\Api\V1\OrganizationPortalController;
use App\Http\Controllers\Api\V1\OrganizationReviewController;
use App\Http\Controllers\Api\V1\PasswordResetController;
use App\Http\Controllers\Api\V1\PaymentAccountController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PlatformAuthController;
use App\Http\Controllers\Api\V1\PlatformErrorCodeController;
use App\Http\Controllers\Api\V1\PlatformNewsController;
use App\Http\Controllers\Api\V1\PlatformOperatorController;
use App\Http\Controllers\Api\V1\PlatformPaymentController;
use App\Http\Controllers\Api\V1\PlatformReviewController;
use App\Http\Controllers\Api\V1\PlatformSupportController;
use App\Http\Controllers\Api\V1\PlatformTenantController;
use App\Http\Controllers\Api\V1\RefundPaymentController;
use App\Http\Controllers\Api\V1\ResolveDisputeController;
use App\Http\Controllers\Api\V1\ResourceController;
use App\Http\Controllers\Api\V1\ReviewPaymentAccountController;
use App\Http\Controllers\Api\V1\ScheduleController;
use App\Http\Controllers\Api\V1\ServiceController;
use App\Http\Controllers\Api\V1\SlotController;
use App\Http\Controllers\Api\V1\StaffController;
use App\Http\Controllers\Api\V1\SupportBroadcastAuthController;
use App\Http\Controllers\Api\V1\SupportRealtimeConfigController;
use App\Http\Controllers\Api\V1\SupportTicketController;
use App\Http\Controllers\Api\V1\TelegramController;
use App\Http\Controllers\Api\V1\TenantOnboardingController;
use App\Http\Controllers\Api\V1\UserNotificationController;
use App\Http\Controllers\Api\V1\YooKassaWebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')
    ->group(function (): void {
        Route::prefix('platform')->group(function (): void {
            Route::post('/auth/login', [PlatformAuthController::class, 'login'])
                ->middleware('throttle:60,1');
            Route::middleware('auth:platform')->group(function (): void {
                Route::get('/auth/me', [PlatformAuthController::class, 'me']);
                Route::get('/error-codes', [PlatformErrorCodeController::class, 'index']);

                Route::middleware('platform.context')->group(function (): void {
                    Route::post('/auth/logout', [PlatformAuthController::class, 'logout']);
                    Route::get('/operators', [PlatformOperatorController::class, 'index']);
                    Route::post('/operators', [PlatformOperatorController::class, 'store']);
                    Route::post('/operators/{operator}/password', [PlatformOperatorController::class, 'regeneratePassword'])
                        ->whereNumber('operator');
                    Route::delete('/operators/{operator}', [PlatformOperatorController::class, 'disable'])
                        ->whereNumber('operator');
                    Route::get('/organizations', [PlatformTenantController::class, 'index']);
                    Route::post('/organizations/{tenantId}/freeze', [PlatformTenantController::class, 'freeze'])
                        ->whereNumber('tenantId');
                    Route::post('/organizations/{tenantId}/unfreeze', [PlatformTenantController::class, 'unfreeze'])
                        ->whereNumber('tenantId');
                    Route::post('/organizations/{tenantId}/archive', [PlatformTenantController::class, 'archive'])
                        ->whereNumber('tenantId');
                    Route::post('/organizations/{tenantId}/impersonate', [PlatformTenantController::class, 'impersonate'])
                        ->whereNumber('tenantId');
                    Route::post('/impersonate/stop', [PlatformTenantController::class, 'stopImpersonation']);
                    Route::get('/payment-accounts', [PlatformPaymentController::class, 'index']);
                    Route::patch('/payment-accounts/{paymentAccountId}/status', [PlatformPaymentController::class, 'update'])
                        ->whereNumber('paymentAccountId');
                    Route::get('/support/unread-count', [PlatformSupportController::class, 'unreadCount']);
                    Route::get('/support/tickets', [PlatformSupportController::class, 'index']);
                    Route::get('/support/realtime-config', [SupportRealtimeConfigController::class, 'show']);
                    Route::post('/support/broadcasting/auth', SupportBroadcastAuthController::class);
                    Route::get('/support/attachments/{attachmentId}', [PlatformSupportController::class, 'attachment'])
                        ->whereNumber('attachmentId');
                    Route::get('/support/tickets/{ticketId}', [PlatformSupportController::class, 'show'])
                        ->whereNumber('ticketId');
                    Route::post('/support/tickets/{ticketId}/claim', [PlatformSupportController::class, 'claim'])
                        ->whereNumber('ticketId');
                    Route::post('/support/tickets/{ticketId}/messages', [PlatformSupportController::class, 'reply'])
                        ->whereNumber('ticketId');
                    Route::post('/support/tickets/{ticketId}/owner-chat', [PlatformSupportController::class, 'createOwnerChat'])
                        ->whereNumber('ticketId');
                    Route::post('/support/tickets/{ticketId}/resolve', [PlatformSupportController::class, 'resolve'])
                        ->whereNumber('ticketId');
                    Route::get('/news', [PlatformNewsController::class, 'manageIndex']);
                    Route::post('/news', [PlatformNewsController::class, 'store']);
                    Route::put('/news/{articleId}', [PlatformNewsController::class, 'update'])
                        ->whereNumber('articleId');
                    Route::delete('/news/{articleId}', [PlatformNewsController::class, 'destroy'])
                        ->whereNumber('articleId');
                });
            });
        });

        Route::get('/directory', [DirectoryController::class, 'index']);
        Route::get('/directory/filter-options', [DirectoryController::class, 'filterOptions']);
        Route::get('/directory/map', [DirectoryController::class, 'map']);
        Route::get('/directory/{slug}/icon', [DirectoryController::class, 'icon'])
            ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*');
        Route::get('/directory/{slug}/table-photos/{resourceId}', [ResourceController::class, 'tablePhoto'])
            ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
            ->whereNumber('resourceId');
        Route::get('/news', [PlatformNewsController::class, 'index']);
        Route::get('/news/{articleId}', [PlatformNewsController::class, 'show'])
            ->whereNumber('articleId');
        Route::middleware('portal.context:customer')->prefix('customer')->group(function (): void {
            Route::post('/auth/register', [CustomerPortalController::class, 'register'])
                ->middleware('throttle:6,1');
            Route::post('/auth/login', [CustomerPortalController::class, 'login'])
                ->middleware('throttle:60,1');
            Route::get('/auth/me', [CustomerPortalController::class, 'me']);
            Route::post('/auth/logout', [CustomerPortalController::class, 'logout']);
            Route::post('/auth/ensure-tenant', [CustomerPortalController::class, 'ensureTenant']);
            Route::get('/bookings', [CustomerPortalController::class, 'bookings']);
            Route::post('/auth/email/verification/code', [CustomerPortalController::class, 'verifyEmailCode'])
                ->middleware('throttle:6,1');
            Route::post('/auth/email/verification/link', [CustomerPortalController::class, 'verifyEmailLink'])
                ->middleware('throttle:10,1');
            Route::post('/auth/email/verification/resend', [CustomerPortalController::class, 'resendEmailVerification'])
                ->middleware('throttle:3,1');
            Route::put('/auth/profile', [CustomerPortalController::class, 'updateProfile'])
                ->middleware('auth:sanctum');
            Route::put('/auth/preferences', [CustomerPortalController::class, 'updatePreferences'])
                ->middleware('auth:sanctum');
            Route::put('/auth/username', [CustomerPortalController::class, 'updateUsername'])
                ->middleware('auth:sanctum');
            Route::put('/auth/email', [CustomerPortalController::class, 'updateEmail'])
                ->middleware(['auth:sanctum', 'throttle:3,1']);
            Route::put('/auth/password', [CustomerPortalController::class, 'setPassword'])
                ->middleware(['auth:sanctum', 'throttle:6,1']);
            Route::post('/auth/google', [AuthController::class, 'google'])
                ->middleware('throttle:10,1');
            Route::post('/auth/telegram/oidc', [AuthController::class, 'telegramOidc'])
                ->middleware('throttle:10,1');
            Route::post('/auth/telegram/oidc/register', [AuthController::class, 'registerTelegramOidc'])
                ->middleware('throttle:5,1');
            Route::post('/auth/telegram', [AuthController::class, 'telegram'])
                ->middleware('throttle:10,1');
            Route::post('/auth/telegram/register', [AuthController::class, 'registerTelegram'])
                ->middleware('throttle:5,1');
        });
        Route::post('/organization/auth/login', [OrganizationPortalController::class, 'login'])
            ->middleware(['portal.context:organization', 'throttle:60,1']);
        Route::post('/organization/auth/password/forgot', [OrganizationPortalController::class, 'requestPasswordReset'])
            ->middleware(['portal.context:organization', 'throttle:5,1']);
        Route::middleware('platform.review.identity')->group(function (): void {
            Route::get('/platform-reviews', [PlatformReviewController::class, 'index']);
            Route::get('/platform-reviews/{reviewId}/images/{imageIndex}', [PlatformReviewController::class, 'image'])
                ->whereNumber('reviewId')
                ->whereNumber('imageIndex');
            Route::post('/platform-reviews', [PlatformReviewController::class, 'store'])
                ->middleware('throttle:6,1');
        });
        Route::get('/reviews', [OrganizationReviewController::class, 'index']);
        Route::get('/reviews/{reviewId}/images/{imageIndex}', [OrganizationReviewController::class, 'image'])
            ->whereNumber('reviewId')
            ->whereNumber('imageIndex');
        Route::post('/reviews', [OrganizationReviewController::class, 'store'])
            ->middleware(['auth:sanctum', 'tenant.member']);

        Route::post('/webhooks/yookassa', YooKassaWebhookController::class)
            ->middleware('throttle:60,1');
        Route::post('/onboarding', [TenantOnboardingController::class, 'store'])
            ->middleware('throttle:3,1');
        Route::get('/onboarding/slug-suggestions', [TenantOnboardingController::class, 'slugSuggestions'])
            ->middleware('throttle:60,1');
        Route::get('/tenant', [AuthController::class, 'tenant']);
        Route::get('/organization-page/images/{imageId}', [OrganizationPageController::class, 'showImage'])
            ->whereUuid('imageId');
        Route::get('/organization-page', [OrganizationPageController::class, 'show']);
        Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:6,1');
        Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:60,1');
        Route::post('/auth/organization/login', [AuthController::class, 'loginOrganization'])
            ->middleware('throttle:60,1');
        Route::post('/auth/password/forgot', [PasswordResetController::class, 'request'])
            ->middleware('throttle:5,1');
        Route::post('/auth/password/reset', [PasswordResetController::class, 'reset'])
            ->middleware('throttle:6,1');
        Route::post('/auth/email/verification/code', [AuthController::class, 'verifyEmailCode'])
            ->middleware('throttle:6,1');
        Route::post('/auth/email/verification/link', [AuthController::class, 'verifyEmailLink'])
            ->middleware('throttle:10,1');
        Route::post('/auth/email/verification/resend', [AuthController::class, 'resendEmailVerification'])
            ->middleware('throttle:3,1');
        Route::put('/auth/password', [AuthController::class, 'setPassword'])
            ->middleware(['auth:sanctum', 'tenant.member', 'throttle:6,1']);
        Route::get('/auth/google/config', [AuthController::class, 'googleConfig']);
        Route::get('/auth/telegram/main/config', [AuthController::class, 'mainTelegramConfig']);
        Route::post('/auth/google', [AuthController::class, 'google'])->middleware('throttle:10,1');
        Route::post('/auth/google/link', [AuthController::class, 'linkGoogle'])
            ->middleware(['auth:sanctum', 'tenant.member', 'throttle:10,1']);
        Route::post('/auth/telegram/oidc/config', [AuthController::class, 'telegramOidcConfig'])
            ->middleware('throttle:10,1');
        Route::post('/auth/telegram/oidc', [AuthController::class, 'telegramOidc'])
            ->middleware('throttle:10,1');
        Route::post('/auth/telegram/oidc/register', [AuthController::class, 'registerTelegramOidc'])
            ->middleware('throttle:5,1');
        Route::post('/auth/telegram/oidc/link', [AuthController::class, 'linkTelegramOidc'])
            ->middleware(['auth:sanctum', 'tenant.member', 'throttle:10,1']);
        Route::post('/auth/telegram', [AuthController::class, 'telegram'])->middleware('throttle:10,1');
        Route::post('/auth/telegram/register', [AuthController::class, 'registerTelegram'])->middleware('throttle:5,1');
        Route::post('/auth/telegram/link', [AuthController::class, 'linkTelegram'])
            ->middleware(['auth:sanctum', 'tenant.member', 'throttle:10,1']);
        Route::post('/auth/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
        Route::get('/auth/me', [AuthController::class, 'me'])
            ->middleware(['auth:sanctum', 'tenant.member']);
        Route::put('/auth/username', [AuthController::class, 'updateUsername'])
            ->middleware(['auth:sanctum', 'tenant.member']);
        Route::put('/auth/email', [AuthController::class, 'updateEmail'])
            ->middleware(['auth:sanctum', 'tenant.member', 'throttle:3,1']);
        Route::put('/auth/profile', [AuthController::class, 'updateProfile'])
            ->middleware(['auth:sanctum', 'tenant.member']);
        Route::put('/auth/preferences', [AuthController::class, 'updatePreferences'])
            ->middleware(['auth:sanctum', 'tenant.member']);

        Route::get('/locations', [LocationController::class, 'index']);
        Route::get('/locations/{location}', [LocationController::class, 'show']);
        Route::get('/services', [ServiceController::class, 'index']);
        Route::get('/services/{service}', [ServiceController::class, 'show']);
        Route::get('/staff', [StaffController::class, 'index']);
        Route::get('/staff/{staff}', [StaffController::class, 'show']);
        Route::get('/slots', [SlotController::class, 'index']);
        Route::get('/resources', [ResourceController::class, 'index']);
        Route::get('/resources/{resource}/availability', [ResourceController::class, 'availability']);
        Route::get('/restaurant/availability', [ResourceController::class, 'restaurantAvailability']);

        Route::middleware(['auth:sanctum', 'tenant.member'])->group(function (): void {
            Route::get('/notifications', [UserNotificationController::class, 'index']);
            Route::get('/notifications/unread-count', [UserNotificationController::class, 'unreadCount']);
            Route::post('/notifications/read-all', [UserNotificationController::class, 'markAllRead']);
            Route::patch('/notifications/{notificationId}/read', [UserNotificationController::class, 'markRead'])
                ->whereNumber('notificationId');
            Route::get('/notifications/preferences', [UserNotificationController::class, 'preferences']);
            Route::put('/notifications/preferences', [UserNotificationController::class, 'updatePreferences']);
            Route::get('/organization-chat/unread-count', [OrganizationChatController::class, 'unreadCount']);
            Route::get('/organization-chat', [OrganizationChatController::class, 'customerShow']);
            Route::post('/organization-chat/messages', [OrganizationChatController::class, 'customerReply']);
            Route::get('/organization-chat/attachments/{attachmentId}', [OrganizationChatController::class, 'attachment'])
                ->whereNumber('attachmentId');
            Route::get('/support/realtime-config', [SupportRealtimeConfigController::class, 'show']);
            Route::post('/support/broadcasting/auth', SupportBroadcastAuthController::class);
            Route::get('/support/unread-count', [SupportTicketController::class, 'unreadCount']);
            Route::get('/support/tickets', [SupportTicketController::class, 'index']);
            Route::get('/support/attachments/{attachmentId}', [SupportTicketController::class, 'attachment'])
                ->whereNumber('attachmentId');
            Route::post('/support/tickets', [SupportTicketController::class, 'store']);
            Route::get('/support/tickets/{ticketId}', [SupportTicketController::class, 'show'])
                ->whereNumber('ticketId');
            Route::post('/support/tickets/{ticketId}/messages', [SupportTicketController::class, 'reply'])
                ->whereNumber('ticketId');
        });
        Route::get('/telegram/worker/config/{tenant}', [TelegramController::class, 'workerConfig'])
            ->whereNumber('tenant');
        Route::post('/telegram/worker/marketing/{tenant}', [TelegramController::class, 'updateMarketingSubscription'])
            ->whereNumber('tenant');
        Route::post('/telegram/internal-webhook/{tenant}', [TelegramController::class, 'webhook'])
            ->whereNumber('tenant');

        Route::get('/staff/me/schedule', [ScheduleController::class, 'showMine'])
            ->middleware(['auth:sanctum', 'tenant.member', 'tenant.staff']);

        Route::middleware(['auth:sanctum', 'tenant.member', 'tenant.manager'])->group(function (): void {
            Route::get('/manage/organization-icon', [OrganizationIconController::class, 'show']);
            Route::post('/manage/organization-icon', [OrganizationIconController::class, 'store']);
            Route::delete('/manage/organization-icon', [OrganizationIconController::class, 'destroy']);
            Route::put('/manage/organization-icon', [OrganizationIconController::class, 'updateDescription']);
            Route::get('/manage/client-chats', [OrganizationChatController::class, 'managerIndex']);
            Route::get('/manage/client-chats/{chatId}', [OrganizationChatController::class, 'managerShow'])
                ->whereNumber('chatId');
            Route::post('/manage/client-chats/{chatId}/claim', [OrganizationChatController::class, 'claim'])
                ->whereNumber('chatId');
            Route::post('/manage/client-chats/{chatId}/messages', [OrganizationChatController::class, 'managerReply'])
                ->whereNumber('chatId');
            Route::get('/manage/dashboard', DashboardController::class);
            Route::get('/manage/organization-page', [OrganizationPageController::class, 'manage']);
            Route::get('/manage/organization-page/images', [OrganizationPageController::class, 'images']);
            Route::post('/manage/organization-page/images', [OrganizationPageController::class, 'uploadImage'])
                ->middleware('throttle:10,1');
            Route::put('/manage/organization-page/images/{imageId}', [OrganizationPageController::class, 'replaceImage'])
                ->whereUuid('imageId');
            Route::delete('/manage/organization-page/images/{imageId}', [OrganizationPageController::class, 'deleteImage'])
                ->whereUuid('imageId');
            Route::post('/manage/organization-page/drafts', [OrganizationPageController::class, 'createDraft']);
            Route::put('/manage/organization-page/drafts/{draftId}', [OrganizationPageController::class, 'saveDraft'])
                ->whereUuid('draftId');
            Route::delete('/manage/organization-page/drafts/{draftId}', [OrganizationPageController::class, 'deleteDraft'])
                ->whereUuid('draftId');
            Route::post('/manage/organization-page/drafts/{draftId}/publish', [OrganizationPageController::class, 'publish'])
                ->whereUuid('draftId');
            Route::get('/manage/payments', ManagePaymentController::class);
            Route::get('/manage/payments/account', [PaymentAccountController::class, 'show']);
            Route::put('/manage/payments/account', [PaymentAccountController::class, 'update']);
            Route::get('/manage/booking-settings', [BookingSettingsController::class, 'show']);
            Route::put('/manage/booking-settings', [BookingSettingsController::class, 'update']);
            Route::get('/manage/locations/{location}/business-schedule', [LocationScheduleController::class, 'show']);
            Route::put('/manage/locations/{location}/business-schedule', [LocationScheduleController::class, 'update']);
            Route::post('/manage/locations/{location}/closures', [LocationScheduleController::class, 'storeClosure']);
            Route::delete('/manage/locations/{location}/closures/{date}', [LocationScheduleController::class, 'destroyClosure']);
            Route::get('/manage/services', [ServiceController::class, 'manageIndex']);
            Route::get('/manage/staff', [StaffController::class, 'manageIndex']);

            Route::post('/locations', [LocationController::class, 'store']);
            Route::patch('/locations/{location}', [LocationController::class, 'update']);

            Route::post('/services', [ServiceController::class, 'store']);
            Route::patch('/services/{service}', [ServiceController::class, 'update']);
            Route::delete('/services/{service}', [ServiceController::class, 'destroy']);

            Route::get('/manage/resources', [ResourceController::class, 'manageIndex']);
            Route::post('/resources', [ResourceController::class, 'store']);
            Route::patch('/resources/{resource}', [ResourceController::class, 'update']);
            Route::post('/resources/{resource}/photo', [ResourceController::class, 'uploadTablePhoto'])
                ->middleware('throttle:10,1');
            Route::delete('/resources/{resource}/photo', [ResourceController::class, 'deleteTablePhoto']);
            Route::delete('/resources/{resource}', [ResourceController::class, 'destroy']);

            Route::post('/staff', [StaffController::class, 'store']);
            Route::patch('/staff/{staff}', [StaffController::class, 'update']);
            Route::delete('/staff/{staff}', [StaffController::class, 'destroy']);
            Route::put('/staff/{staff}/account', [StaffController::class, 'createAccount']);
            Route::post('/staff/{staff}/account/password', [StaffController::class, 'regenerateAccountPassword']);

            Route::get('/staff/{staff}/schedule', [ScheduleController::class, 'show']);
            Route::put('/staff/{staff}/schedule', [ScheduleController::class, 'update']);
            Route::put('/staff/{staff}/schedule/exceptions/{date}', [ScheduleController::class, 'updateException']);
            Route::delete('/staff/{staff}/schedule/exceptions/{date}', [ScheduleController::class, 'destroyException']);

            Route::post('/bookings/{booking}/confirm', [BookingController::class, 'confirm']);
            Route::get('/manage/telegram-bot', [TelegramController::class, 'bot']);
            Route::put('/manage/telegram-bot', [TelegramController::class, 'connectBot']);
            Route::post('/manage/telegram-bot/refresh', [TelegramController::class, 'refreshBot'])
                ->middleware('throttle:10,1');
            Route::put('/manage/telegram-bot/profile', [TelegramController::class, 'updateBotProfile']);
            Route::delete('/manage/telegram-bot', [TelegramController::class, 'disconnectBot']);
            Route::post('/manage/telegram-broadcasts', [TelegramController::class, 'broadcast']);
            Route::post('/manage/payments/{payment}/refund', [RefundPaymentController::class, 'store']);
        });

        Route::patch('/platform/payments/accounts/{paymentAccount}/status', [ReviewPaymentAccountController::class, 'update'])
            ->middleware(['auth:sanctum', 'payments.platform_admin']);
        Route::patch('/platform/payments/disputes/{dispute}/resolve', [ResolveDisputeController::class, 'update'])
            ->middleware(['auth:sanctum', 'payments.platform_admin']);

        Route::middleware(['auth:sanctum', 'tenant.member'])->group(function (): void {
            Route::get('/bookings', [BookingController::class, 'index']);
            Route::post('/bookings', [BookingController::class, 'store']);
            Route::get('/bookings/{booking}', [BookingController::class, 'show']);
            Route::post('/bookings/{booking}/complete', [BookingController::class, 'complete']);
            Route::post('/bookings/{booking}/cancel', [BookingController::class, 'cancel']);
            Route::post('/bookings/{booking}/reschedule', [BookingController::class, 'reschedule']);
            Route::post('/bookings/{booking}/demo-payment', [DemoPaymentController::class, 'store']);
            Route::post('/bookings/{booking}/demo-payment/result', [DemoPaymentController::class, 'complete']);
            Route::post('/bookings/{booking}/payment', [PaymentController::class, 'store']);
            Route::post('/payments/{payment}/disputes', [DisputeController::class, 'store']);
            Route::get('/telegram/subscription', [TelegramController::class, 'subscription']);
            Route::post('/telegram/subscription', [TelegramController::class, 'connectNotifications']);
            Route::put('/telegram/subscription', [TelegramController::class, 'updateSubscription']);
            Route::delete('/telegram/subscription', [TelegramController::class, 'disconnectNotifications']);
        });
    });
