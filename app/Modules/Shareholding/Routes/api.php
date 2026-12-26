<?php

declare(strict_types=1);

use App\Modules\Shareholding\Http\Controllers\MemberController;
use App\Modules\Shareholding\Http\Controllers\MemberRequestController;
use App\Modules\Shareholding\Http\Controllers\ShareCertificateController;
use App\Modules\Shareholding\Http\Controllers\ShareholdingReportController;
use App\Modules\Shareholding\Http\Controllers\ShareSubscriptionController;
use App\Modules\Shareholding\Http\Controllers\ShareTermsController;
use App\Modules\Shareholding\Http\Controllers\SurplusDistributionController;
use App\Modules\Shareholding\Http\Controllers\SurplusPolicyController;
use App\Modules\Shareholding\Http\Middleware\EnsureShareholdingEnabled;
use Illuminate\Support\Facades\Route;

Route::prefix('shareholding')
    ->name('shareholding.')
    ->middleware([EnsureShareholdingEnabled::class, 'auth:sanctum'])
    ->group(function (): void {

        // التقارير
        Route::get('summary', [ShareholdingReportController::class, 'summary']);
        Route::get('reconciliation', [ShareholdingReportController::class, 'reconciliation']);

        // المساهمون وأسهمهم
        Route::apiResource('members', MemberController::class);
        Route::apiResource('share-terms', ShareTermsController::class)->only(['index', 'store', 'destroy'])->parameters(['share-terms' => 'share_terms']);
        Route::get('subscriptions/quote', [ShareSubscriptionController::class, 'quote']);
        Route::post('subscriptions/import-opening', [ShareSubscriptionController::class, 'importOpening']);
        Route::post('subscriptions/{subscription}/pay', [ShareSubscriptionController::class, 'pay']);
        Route::post('subscriptions/{subscription}/cancel', [ShareSubscriptionController::class, 'cancel']);
        Route::apiResource('subscriptions', ShareSubscriptionController::class)->only(['index', 'store', 'show']);
        Route::apiResource('certificates', ShareCertificateController::class)->only(['index', 'show']);

        // التنازل وإنهاء العضوية
        Route::post('requests/{member_request}/approve', [MemberRequestController::class, 'approve']);
        Route::post('requests/{member_request}/settle', [MemberRequestController::class, 'settle']);
        Route::post('requests/{member_request}/reject', [MemberRequestController::class, 'reject']);
        Route::post('requests/{member_request}/cancel', [MemberRequestController::class, 'cancel']);
        Route::post('requests/{member_request}/pay', [MemberRequestController::class, 'pay']);
        Route::apiResource('requests', MemberRequestController::class)->only(['index', 'store', 'show'])->parameters(['requests' => 'member_request']);

        // توزيع الفائض
        Route::get('policies/templates', [SurplusPolicyController::class, 'templates']);
        Route::apiResource('policies', SurplusPolicyController::class)->only(['index', 'store', 'destroy']);
        Route::get('distributions/dividend-balances', [SurplusDistributionController::class, 'dividendBalances']);
        Route::post('distributions/pay-dividends', [SurplusDistributionController::class, 'payDividends']);
        Route::post('distributions/{distribution}/approve', [SurplusDistributionController::class, 'approve']);
        Route::post('distributions/{distribution}/cancel', [SurplusDistributionController::class, 'cancel']);
        Route::apiResource('distributions', SurplusDistributionController::class)->only(['index', 'store', 'show', 'destroy']);
    });
