<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\Admin\BetaFeedbackController as AdminBetaFeedbackController;
use App\Http\Controllers\Api\V1\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Api\V1\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\V1\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Api\V1\Auth\AuthenticationStatusController;
use App\Http\Controllers\Api\V1\Auth\MobileAuthenticationController;
use App\Http\Controllers\Api\V1\Auth\NewPasswordController;
use App\Http\Controllers\Api\V1\Auth\PasswordResetLinkController;
use App\Http\Controllers\Api\V1\Auth\RegisteredUserController;
use App\Http\Controllers\Api\V1\AuthenticatedUserController;
use App\Http\Controllers\Api\V1\BetaFeedbackController;
use App\Http\Controllers\Api\V1\BibleReaderController;
use App\Http\Controllers\Api\V1\BibleStudyController;
use App\Http\Controllers\Api\V1\BillingController;
use App\Http\Controllers\Api\V1\DailyActivityController;
use App\Http\Controllers\Api\V1\DeviceTokenController;
use App\Http\Controllers\Api\V1\DevotionalActivityController;
use App\Http\Controllers\Api\V1\DevotionalController;
use App\Http\Controllers\Api\V1\DevotionalReminderPreferenceController;
use App\Http\Controllers\Api\V1\EntitlementController;
use App\Http\Controllers\Api\V1\MobilePurchaseController;
use App\Http\Controllers\Api\V1\MobileYoutubeConnectionController;
use App\Http\Controllers\Api\V1\NotificationPreferenceController;
use App\Http\Controllers\Api\V1\PasswordController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\PromotionalBannerController;
use App\Http\Controllers\Api\V1\PushSubscriptionController;
use App\Http\Controllers\Api\V1\ReadingPlanController;
use App\Http\Controllers\Api\V1\ReadingPlanProgressController;
use App\Http\Controllers\Api\V1\ScriptureController;
use App\Http\Controllers\Api\V1\SermonCompanionAttachmentController;
use App\Http\Controllers\Api\V1\SermonCompanionController;
use App\Http\Controllers\Api\V1\SermonCompanionDevotionalController;
use App\Http\Controllers\Api\V1\SermonCompanionJournalController;
use App\Http\Controllers\Api\V1\SermonCompanionMemoryController;
use App\Http\Controllers\Api\V1\SermonController;
use App\Http\Controllers\Api\V1\SermonConversationController;
use App\Http\Controllers\Api\V1\SermonMediaController;
use App\Http\Controllers\Api\V1\SermonMessageController;
use App\Http\Controllers\Api\V1\SermonNotesController;
use App\Http\Controllers\Api\V1\SermonProcessingController;
use App\Http\Controllers\Api\V1\SermonStatusController;
use App\Http\Controllers\Api\V1\SermonTranscriptController;
use App\Http\Controllers\Api\V1\TestPushNotificationController;
use App\Http\Controllers\Api\V1\UserReadingPlanController;
use App\Http\Controllers\Api\V1\YoutubeConnectionController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::get('/auth/status', AuthenticationStatusController::class)->name('auth.status');

    Route::prefix('mobile/auth')->name('mobile.auth.')->group(function (): void {
        Route::post('/login', [MobileAuthenticationController::class, 'login'])->middleware('throttle:login')->name('login');
        Route::post('/register', [MobileAuthenticationController::class, 'register'])->middleware('throttle:registration')->name('register');
    });

    Route::middleware('guest:web')->group(function (): void {
        Route::post('/auth/register', RegisteredUserController::class)
            ->middleware('throttle:registration')
            ->name('auth.register');
        Route::post('/auth/forgot-password', PasswordResetLinkController::class)
            ->middleware('throttle:password-reset-link')
            ->name('auth.password.email');
        Route::post('/auth/reset-password', NewPasswordController::class)
            ->middleware('throttle:password-reset')
            ->name('auth.password.update');
    });

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/mobile/auth/logout', [MobileAuthenticationController::class, 'logout'])->name('mobile.auth.logout');
        Route::delete('/user', [AccountController::class, 'destroy'])->name('user.destroy');
        Route::post('/mobile/device-tokens', [DeviceTokenController::class, 'store'])->name('mobile.device-tokens.store');
        Route::delete('/mobile/device-tokens', [DeviceTokenController::class, 'destroy'])->name('mobile.device-tokens.destroy');
        Route::get('/mobile/notification-preferences', [NotificationPreferenceController::class, 'show'])->name('mobile.notification-preferences.show');
        Route::put('/mobile/notification-preferences', [NotificationPreferenceController::class, 'update'])->name('mobile.notification-preferences.update');
        Route::post('/mobile/purchases/verify', [MobilePurchaseController::class, 'verify'])->middleware('throttle:billing')->name('mobile.purchases.verify');
        Route::get('/mobile/purchases/status', [MobilePurchaseController::class, 'status'])->name('mobile.purchases.status');
        Route::get('/user', [AuthenticatedUserController::class, 'show'])->name('user.show');
        Route::patch('/user/profile', [ProfileController::class, 'update'])->name('user.profile.update');
        Route::put('/user/password', [PasswordController::class, 'update'])->name('user.password.update');
        Route::post('/auth/logout', [AuthenticatedSessionController::class, 'destroy'])->name('auth.logout');
        Route::get('/entitlements', EntitlementController::class)->name('entitlements.show');
        Route::get('/billing', [BillingController::class, 'show'])->name('billing.show');
        Route::post('/billing/checkout', [BillingController::class, 'checkout'])->middleware('throttle:billing')->name('billing.checkout');
        Route::post('/billing/portal', [BillingController::class, 'portal'])->middleware('throttle:billing')->name('billing.portal');
        Route::get('/promotional-banners', [PromotionalBannerController::class, 'index'])->name('promotional-banners.index');
        Route::prefix('admin')->name('admin.')->middleware('can:view-admin')->group(function (): void {
            Route::get('/dashboard', AdminDashboardController::class)->name('dashboard.show');
            Route::get('/beta-feedback', [AdminBetaFeedbackController::class, 'index'])->name('beta-feedback.index');
            Route::apiResource('users', AdminUserController::class)->only(['index', 'show']);
            Route::get('/promotional-banners', [PromotionalBannerController::class, 'adminIndex'])->name('promotional-banners.index');
            Route::apiResource('promotional-banners', PromotionalBannerController::class)
                ->except(['index'])->parameters(['promotional-banners' => 'promotionalBanner']);
        });

        Route::get('/scriptures', ScriptureController::class)->name('scriptures.index');
        Route::prefix('bible')->name('bible.')->group(function (): void {
            Route::get('/translations', [BibleReaderController::class, 'translations'])->name('translations.index');
            Route::get('/books', [BibleReaderController::class, 'books'])->name('books.index');
            Route::get('/search', [BibleReaderController::class, 'search'])->name('search');
            Route::get('/{book}/chapters', [BibleReaderController::class, 'chapters'])->name('chapters.index');
            Route::get('/{book}/chapters/{chapter}', [BibleReaderController::class, 'passage'])->name('passages.show');
        });
        Route::post('/beta-feedback', [BetaFeedbackController::class, 'store'])
            ->middleware('throttle:beta-feedback')
            ->name('beta-feedback.store');
        Route::apiResource('bible-studies', BibleStudyController::class)
            ->only(['index', 'store', 'show', 'update'])
            ->middlewareFor('store', 'throttle:bible-study-generation');
        Route::get('/devotionals/today', [DevotionalController::class, 'today'])->name('devotionals.today');
        Route::post('/devotionals/activity', DevotionalActivityController::class)->name('devotionals.activity.store');
        Route::apiResource('devotionals', DevotionalController::class)->only(['index', 'store', 'show'])
            ->middlewareFor('store', 'throttle:devotional-generation');
        Route::post('/sermons/{sermon}/devotional', [DevotionalController::class, 'fromSermon'])
            ->middleware(['throttle:sermon-devotional', 'throttle:devotional-generation'])
            ->name('sermons.devotional.store');

        Route::get('/daily-activity', DailyActivityController::class)->name('daily-activity.show');
        Route::get('/devotional-reminder-preferences', [DevotionalReminderPreferenceController::class, 'show'])
            ->name('devotional-reminder-preferences.show');
        Route::put('/devotional-reminder-preferences', [DevotionalReminderPreferenceController::class, 'update'])
            ->name('devotional-reminder-preferences.update');
        Route::post('/push-subscriptions', [PushSubscriptionController::class, 'store'])
            ->name('push-subscriptions.store');
        Route::delete('/push-subscriptions', [PushSubscriptionController::class, 'destroy'])
            ->name('push-subscriptions.destroy');
        Route::post('/push-subscriptions/test', TestPushNotificationController::class)
            ->middleware('throttle:test-push-notification')
            ->name('push-subscriptions.test');

        Route::apiResource('reading-plans', ReadingPlanController::class)
            ->only(['index', 'show'])
            ->parameters(['reading-plans' => 'readingPlan']);
        Route::get('/reading-plan-enrollments', [UserReadingPlanController::class, 'index'])
            ->name('reading-plan-enrollments.index');
        Route::get('/reading-plan-enrollments/{userReadingPlan}', [UserReadingPlanController::class, 'show'])
            ->name('reading-plan-enrollments.show');
        Route::post('/reading-plans/{readingPlan}/enrollments', [UserReadingPlanController::class, 'store'])
            ->name('reading-plans.enrollments.store');
        Route::put('/reading-plan-enrollments/{userReadingPlan}/days/{readingPlanDay}', [ReadingPlanProgressController::class, 'update'])
            ->name('reading-plan-enrollments.days.update');

        Route::apiResource('sermons', SermonController::class)
            ->middlewareFor('store', 'throttle:sermon-submission');
        Route::apiResource('sermon-companions', SermonCompanionController::class)
            ->parameters(['sermon-companions' => 'sermon_companion']);
        Route::post('/sermon-companions/{sermon_companion}/recap', [SermonCompanionController::class, 'recap'])
            ->middleware('throttle:devotional-generation');
        Route::post('/sermon-companions/{sermon_companion}/attachments', SermonCompanionAttachmentController::class)
            ->middleware('throttle:sermon-submission');
        Route::post('/sermon-companions/{sermon_companion}/devotional-plans', [SermonCompanionDevotionalController::class, 'store'])
            ->middleware('throttle:devotional-generation');
        Route::get('/sermon-companion-plans/{plan}/days', [SermonCompanionDevotionalController::class, 'days']);
        Route::post('/sermon-companion-days/{day}/complete', [SermonCompanionDevotionalController::class, 'complete']);
        Route::get('/sermon-companions/{sermon_companion}/journal', [SermonCompanionJournalController::class, 'index']);
        Route::post('/sermon-companions/{sermon_companion}/journal', [SermonCompanionJournalController::class, 'store']);
        Route::delete('/sermon-companion-journal/{entry}', [SermonCompanionJournalController::class, 'destroy']);
        Route::get('/sermon-companions/{sermon_companion}/memory-cards', [SermonCompanionMemoryController::class, 'index']);
        Route::post('/sermon-companion-memory-cards/{memory_card}/practice', [SermonCompanionMemoryController::class, 'practice'])->middleware('throttle:memory-practice');
        Route::post('/sermon-companion-memory-cards/{memory_card}/answers', [SermonCompanionMemoryController::class, 'practice'])->middleware('throttle:memory-practice');
        Route::post('/sermons/{sermon}/transcript', SermonTranscriptController::class)
            ->middleware('throttle:sermon-submission')
            ->name('sermons.transcript.store');
        Route::post('/sermons/{sermon}/media', SermonMediaController::class)
            ->middleware('throttle:sermon-submission')
            ->name('sermons.media.store');
        Route::post('/sermons/{sermon}/process', SermonProcessingController::class)
            ->middleware('throttle:sermon-processing')
            ->name('sermons.process');
        Route::get('/sermons/{sermon}/status', SermonStatusController::class)->name('sermons.status');
        Route::get('/sermons/{sermon}/notes', SermonNotesController::class)->name('sermons.notes');
        Route::get('/sermons/{sermon}/conversation', [SermonConversationController::class, 'show'])
            ->name('sermons.conversation.show');
        Route::get('/sermons/{sermon}/conversation/messages', [SermonMessageController::class, 'index'])
            ->name('sermons.conversation.messages.index');
        Route::post('/sermons/{sermon}/conversation/messages', [SermonMessageController::class, 'store'])
            ->middleware('throttle:sermon-questions')
            ->name('sermons.conversation.messages.store');

        Route::get('/youtube/connection', [YoutubeConnectionController::class, 'show'])
            ->name('youtube.connection.show');
        Route::post('/mobile/youtube/connection', MobileYoutubeConnectionController::class)
            ->middleware('throttle:youtube-connection')
            ->name('mobile.youtube.connection.store');
        Route::delete('/youtube/connection', [YoutubeConnectionController::class, 'destroy'])
            ->middleware('throttle:youtube-connection')
            ->name('youtube.connection.destroy');
    });
});
