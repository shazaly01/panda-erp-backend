<?php

declare(strict_types=1);

use App\Modules\Kitchen\Http\Controllers\CookController;
use App\Modules\Kitchen\Http\Controllers\KitchenMovementController;
use App\Modules\Kitchen\Http\Controllers\KitchenReportController;
use App\Modules\Kitchen\Http\Controllers\KitchenSectionController;
use App\Modules\Kitchen\Http\Controllers\KitchenShiftController;
use App\Modules\Kitchen\Http\Middleware\EnsureKitchenEnabled;
use Illuminate\Support\Facades\Route;

Route::prefix('kitchen')
    ->name('kitchen.')
    ->middleware([EnsureKitchenEnabled::class, 'auth:sanctum'])
    ->group(function (): void {
        Route::get('sections/options', [KitchenSectionController::class, 'options'])->name('sections.options');
        Route::apiResource('sections', KitchenSectionController::class)->whereNumber('section');
        Route::get('sections/{section}/count-sheet', [KitchenSectionController::class, 'countSheet'])->name('sections.count-sheet');
        Route::get('sections/{section}/dishes', [KitchenSectionController::class, 'dishes'])->name('sections.dishes');
        Route::get('sections/{section}/last-issue', [KitchenSectionController::class, 'lastIssue'])->name('sections.last-issue');
        Route::post('sections/{section}/handover', [KitchenShiftController::class, 'handover'])->name('sections.handover');
        Route::post('sections/{section}/movements', [KitchenMovementController::class, 'store'])->name('sections.movements.store');
        Route::delete('movements/{movement}', [KitchenMovementController::class, 'destroy'])->name('movements.destroy');

        Route::apiResource('cooks', CookController::class)->except('show');

        Route::get('shifts', [KitchenShiftController::class, 'index'])->name('shifts.index');
        Route::get('shifts/{shift}', [KitchenShiftController::class, 'show'])->name('shifts.show');
        Route::put('shifts/{shift}/counts', [KitchenShiftController::class, 'correct'])->name('shifts.correct');
        Route::patch('shifts/{shift}/cook', [KitchenShiftController::class, 'changeCook'])->name('shifts.change-cook');

        Route::prefix('reports')->name('reports.')->group(function (): void {
            Route::get('quantities', [KitchenReportController::class, 'quantities'])->name('quantities');
            Route::get('variance', [KitchenReportController::class, 'variance'])->name('variance');
            Route::get('section-costs', [KitchenReportController::class, 'sectionCosts'])->name('section-costs');
            Route::get('losses', [KitchenReportController::class, 'losses'])->name('losses');
            Route::get('alerts', [KitchenReportController::class, 'alerts'])->name('alerts');
        });
    });
