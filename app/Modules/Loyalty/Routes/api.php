<?php

declare(strict_types=1);

use App\Modules\Loyalty\Http\Controllers\CashierController;
use App\Modules\Loyalty\Http\Controllers\LevelController;
use App\Modules\Loyalty\Http\Controllers\MemberController;
use App\Modules\Loyalty\Http\Controllers\OfferController;
use App\Modules\Loyalty\Http\Controllers\ReportController;
use App\Modules\Loyalty\Http\Controllers\SegmentController;
use App\Modules\Loyalty\Http\Controllers\SettingsController;
use App\Modules\Loyalty\Http\Middleware\EnsureLoyaltyEnabled;
use Illuminate\Support\Facades\Route;

// الفاتورة المبيعة بالولاء تُعدَّل ولو أُغلق الموديول بعدها، فيبقى حساب عروضها متاحاً لها وحدها
Route::post('loyalty/quote', [CashierController::class, 'quote'])
    ->middleware(['auth:sanctum', EnsureLoyaltyEnabled::class . ':' . EnsureLoyaltyEnabled::OR_SOLD_INVOICE])
    ->name('loyalty.quote');

Route::prefix('loyalty')
    ->name('loyalty.')
    ->middleware([EnsureLoyaltyEnabled::class, 'auth:sanctum'])
    ->group(function (): void {
        // الكاشير وقت البيع
        Route::get('members/lookup', [MemberController::class, 'lookup'])->name('members.lookup');
        Route::get('approvers', [CashierController::class, 'approvers'])->name('approvers');
        Route::post('redemptions/approve', [CashierController::class, 'approve'])->name('redemptions.approve');
        Route::put('my-pin', [CashierController::class, 'setPin'])->name('my-pin');

        Route::get('members', [MemberController::class, 'index'])->name('members.index');
        Route::post('members', [MemberController::class, 'store'])->name('members.store');
        Route::post('members/bulk', [MemberController::class, 'bulk'])->name('members.bulk');
        Route::get('members/{member}', [MemberController::class, 'show'])->whereNumber('member')->name('members.show');
        Route::patch('members/{member}', [MemberController::class, 'update'])->whereNumber('member')->name('members.update');
        Route::post('members/{member}/transfer', [MemberController::class, 'transfer'])->whereNumber('member')->name('members.transfer');
        Route::get('members/{member}/points', [MemberController::class, 'points'])->whereNumber('member')->name('members.points');
        Route::post('members/{member}/adjust', [MemberController::class, 'adjust'])->whereNumber('member')->name('members.adjust');

        Route::apiResource('segments', SegmentController::class)->except('show');
        Route::apiResource('levels', LevelController::class)->except('show');
        Route::get('settings', [SettingsController::class, 'show'])->name('settings.show');
        Route::put('settings', [SettingsController::class, 'update'])->name('settings.update');

        Route::post('offers/preview', [OfferController::class, 'preview'])->name('offers.preview');
        Route::apiResource('offers', OfferController::class)->whereNumber('offer');
        Route::post('offers/{offer}/duplicate', [OfferController::class, 'duplicate'])->whereNumber('offer')->name('offers.duplicate');
        Route::post('offers/{offer}/stop', [OfferController::class, 'stop'])->whereNumber('offer')->name('offers.stop');

        Route::prefix('reports')->name('reports.')->group(function (): void {
            Route::get('offers', [ReportController::class, 'offers'])->name('offers');
            Route::get('liability', [ReportController::class, 'liability'])->name('liability');
            Route::get('review', [ReportController::class, 'review'])->name('review');
        });
    });
