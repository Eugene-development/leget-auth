<?php

use App\Http\Controllers\AccountRoleController;
use App\Http\Controllers\AdminAuthController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ClientAuthController;
use App\Http\Controllers\EngagementTrackingController;
use App\Http\Controllers\Crm\CrmIntakeController;
use App\Http\Controllers\GoalRequestCountsController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PartnerApplicationController;
use App\Http\Controllers\PartnerCompanyCardController;
use App\Http\Controllers\PasswordRecoveryController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SmsAuthController;
use App\Http\Controllers\UniversityController;
use App\Http\Middleware\PrivatePasswordRecoveryResponse;
use App\Http\Middleware\ResolveFormSiteContext;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — LEGET Auth
|--------------------------------------------------------------------------
*/

Route::post('/goals/{site}/requests', [GoalRequestCountsController::class, 'daily'])
    ->middleware(['auth:api', 'throttle:60,1']);
Route::post('/goals/{site}/request-counts', GoalRequestCountsController::class)
    ->middleware(['auth:api', 'throttle:60,1']);

Route::post('/sms/request', [SmsAuthController::class, 'request'])->middleware('throttle:30,1');
// Only the purpose-signed leget-main gateway context is accepted here.
Route::post('/track/form-goal', [GoalRequestCountsController::class, 'record'])
    ->middleware([ResolveFormSiteContext::class, 'throttle:120,1,goal-delivery:']);
Route::post("/track/lead", App\Http\Controllers\LeadVisitController::class)->middleware([ResolveFormSiteContext::class, "throttle:30,1,lead-visit:"]);
Route::post('/track/engagement', [EngagementTrackingController::class, 'track']);
Route::post('/sms/verify', [SmsAuthController::class, 'verify'])->middleware('throttle:60,1');

// ─── Public auth routes ───────────────────────────────────────────────────────
Route::post('/admin/login', [AdminAuthController::class, 'login'])->middleware('throttle:5,1');

Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
    Route::post('/password/forgot', [PasswordRecoveryController::class, 'forgot'])->middleware([PrivatePasswordRecoveryResponse::class, 'throttle:password-recovery']);
    Route::post('/password/reset', [PasswordRecoveryController::class, 'reset'])->middleware([PrivatePasswordRecoveryResponse::class, 'throttle:password-recovery']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Email verification (no auth required — link from email)
    Route::get('/email-verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])
        ->name('verification.verify');
});

// ─── Client auth routes (роль «Клиент») ───────────────────────────────────────
//
// Обслуживают личный кабинет посетителя сайта тенанта (leget-main). Вызываются
// серверной частью leget-main, поэтому лимит считается по email, а не по IP:
// все запросы приходят с одного адреса контейнера, и throttle по IP запер бы
// вход сразу всем. См. RateLimiter 'client-auth' в AppServiceProvider.
Route::prefix('client')->group(function () {
    Route::post('/register', [ClientAuthController::class, 'register'])->middleware('throttle:client-auth');
    Route::post('/login', [ClientAuthController::class, 'login'])->middleware('throttle:client-auth');
});

// ─── Заявка на партнёрство ────────────────────────────────────────────────────
//
// Без `can:partner.cabinet`: заявку подаёт КЛИЕНТ, партнёром он станет только
// после разбора. Способность здесь заперла бы дверь ровно тем, ради кого
// маршрут существует.
Route::prefix('partner')->middleware('auth:api')->group(function () {
    Route::post('/apply', [PartnerApplicationController::class, 'apply'])->middleware([ResolveFormSiteContext::class, 'throttle:10,1']);
    Route::get('/application', [PartnerApplicationController::class, 'mine']);
    Route::get('/company-card', [PartnerCompanyCardController::class, 'show'])->middleware('can:partner.cabinet');
    Route::put('/company-card', [PartnerCompanyCardController::class, 'update'])->middleware(['can:partner.cabinet', 'throttle:20,1']);
    Route::middleware(['can:partner.cabinet', 'throttle:10,1'])->group(function () {
        Route::post('/company-card/logo', [PartnerCompanyCardController::class, 'uploadLogo']);
        Route::delete('/company-card/logo', [PartnerCompanyCardController::class, 'removeLogo']);
    });
});

// ─── «Кто я»: профиль вошедшего любой роли ────────────────────────────────────
//
// Без `can:`: маршрут отвечает и клиенту, и партнёру, и админу — leget-main по
// нему решает, чей кабинет показывать. Границей доступа к самому кабинету
// остаются способности на маршрутах данных, а не этот ответ.
Route::prefix('session')->middleware('auth:api')->group(function () {
    Route::get('/me', [SessionController::class, 'me']);
});

// ─── Protected auth routes (require valid JWT) ────────────────────────────────
Route::prefix('auth')->middleware('auth:api')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/email-verify/resend', [AuthController::class, 'resendVerification']);
});

// ─── Contact form notification (public, throttled) ───────────────────────────
Route::post('/notify/contact', [NotificationController::class, 'sendContactNotification'])
    ->middleware([ResolveFormSiteContext::class, 'throttle:10,1']);

Route::post('/notify/service-request', [NotificationController::class, 'sendServiceRequestNotification'])
    ->middleware([ResolveFormSiteContext::class, 'throttle:10,1']);

Route::post('/client/activate', [AccountRoleController::class, 'client'])->middleware(['auth:api', 'throttle:10,1']);
Route::post('/auth/activate-owner', [AccountRoleController::class, 'owner'])->middleware(['auth:api', 'throttle:10,1']);
Route::post('/university/login', [ClientAuthController::class, 'login'])->name('university.login')->middleware('throttle:client-auth');

// University: public program, protected educational content and server-side grading.
Route::post('/university/register', [ClientAuthController::class, 'register'])
    ->name('university.register')->middleware('throttle:client-auth');
Route::get('/university/catalog', [UniversityController::class, 'catalog']);
Route::post('/university/verify-certificate', [UniversityController::class, 'verifyCertificate'])
    ->middleware('throttle:university-verification');
Route::post('/university/enroll', [UniversityController::class, 'enroll'])
    ->middleware(['auth:api', 'throttle:10,1']);
Route::prefix('university')->middleware(['auth:api', 'can:university.study'])->group(function () {
    Route::get('/interviews', [UniversityController::class, 'interviews']);
    Route::get('/interviews/{slug}', [UniversityController::class, 'interviews']);
    Route::get('/resources', [UniversityController::class, 'resources']);
    Route::post('/lesson-feedback', [UniversityController::class, 'feedback'])->middleware('throttle:10,1');
    Route::get('/dashboard', [UniversityController::class, 'dashboard']);
    Route::get('/courses/{slug}', [UniversityController::class, 'course']);
    Route::post('/courses/{slug}/assess', [UniversityController::class, 'assess'])->middleware('throttle:30,1');
    Route::get('/certificates/{id}', [UniversityController::class, 'certificate']);
});

Route::prefix('crm/sites/{site}')->middleware(['auth:api', 'throttle:60,1'])->group(function () {
    Route::post('/offline', [CrmIntakeController::class, 'offline']);
    Route::get('/attachments/{id}', [CrmIntakeController::class, 'attachment']);
});
