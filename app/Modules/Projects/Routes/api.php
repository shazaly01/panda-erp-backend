<?php

declare(strict_types=1);

use App\Modules\Projects\Http\Controllers\ProjectController;
use App\Modules\Projects\Http\Controllers\ProjectSettlementController;
use App\Modules\Projects\Http\Middleware\EnsureProjectsEnabled;
use Illuminate\Support\Facades\Route;

Route::prefix('projects')
    ->name('projects.')
    ->middleware([EnsureProjectsEnabled::class, 'auth:sanctum'])
    ->group(function (): void {

        // مستحقات المشرفين وصرفها
        Route::get('supervisors/balances', [ProjectSettlementController::class, 'balances']);
        Route::post('supervisors/pay', [ProjectSettlementController::class, 'pay']);
        Route::post('settlements/{settlement}/cancel', [ProjectSettlementController::class, 'cancel']);

        // المشاريع وتسوية نصيب مشرفيها
        Route::get('year-overview', [ProjectController::class, 'yearOverview']);
        Route::get('/', [ProjectController::class, 'index'])->name('index');
        Route::post('/', [ProjectController::class, 'store'])->name('store');
        Route::get('{project}', [ProjectController::class, 'show'])->whereNumber('project')->name('show');
        Route::match(['put', 'patch'], '{project}', [ProjectController::class, 'update'])->whereNumber('project')->name('update');
        Route::delete('{project}', [ProjectController::class, 'destroy'])->whereNumber('project')->name('destroy');
        Route::get('{project}/settlement-preview', [ProjectSettlementController::class, 'preview'])->whereNumber('project');
        Route::post('{project}/settle', [ProjectSettlementController::class, 'store'])->whereNumber('project');
    });
