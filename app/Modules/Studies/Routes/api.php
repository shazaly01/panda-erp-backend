<?php

declare(strict_types=1);

namespace App\Modules\Studies\Routes;

use App\Modules\Studies\Http\Controllers\BroadcastController;
use App\Modules\Studies\Http\Controllers\DollarRateController;
use App\Modules\Studies\Http\Controllers\ItemController;
use App\Modules\Studies\Http\Controllers\LeadController;
use App\Modules\Studies\Http\Controllers\PriceController;
use App\Modules\Studies\Http\Controllers\RegionController;
use App\Modules\Studies\Http\Controllers\SettingsController;
use App\Modules\Studies\Http\Controllers\StudiesAppController;
use App\Modules\Studies\Http\Controllers\StudyController;
use App\Modules\Studies\Http\Controllers\SupplierTermsController;
use App\Modules\Studies\Http\Middleware\EnsureStudiesEnabled;
use Illuminate\Support\Facades\Route;

// التطبيق العام دون دخول. الحدود واسعة لأن شبكات الهاتف تجمع مشتركين كثيرين خلف عنوان واحد
Route::prefix('studies-app')->middleware(EnsureStudiesEnabled::class)->group(function (): void {

    // ETag: إذا لم يتغير شيء يعود الرد فارغاً، فلا يُستهلك رصيد المستخدم
    Route::middleware(['throttle:600,1,studies-app', 'cache.headers:public;max_age=60;etag'])->group(function (): void {
        Route::get('home', [StudiesAppController::class, 'home']);
        Route::get('studies', [StudiesAppController::class, 'studies']);
        Route::get('studies/{study}', [StudiesAppController::class, 'study'])->whereNumber('study');
    });

    Route::get('photos/{file}', [StudiesAppController::class, 'photo'])->middleware('throttle:600,1,studies-app-photos')->where('file', '[A-Za-z0-9\-]+\.[a-z]+');
    Route::post('requests', [StudiesAppController::class, 'storeLead'])->middleware('throttle:30,10,studies-app-requests');
    Route::post('devices', [StudiesAppController::class, 'storeDevice'])->middleware('throttle:120,10,studies-app-devices');
});

// إدارة الدراسات من داخل النظام
Route::prefix('studies')->name('studies.')->middleware([EnsureStudiesEnabled::class, 'auth:sanctum'])->group(function (): void {

    // الأسعار وما تُبنى عليه
    Route::apiResource('regions', RegionController::class)->except('show');
    Route::apiResource('items', ItemController::class)->except('show');
    Route::get('items/{item}/prices', [PriceController::class, 'history']);
    Route::apiResource('dollar-rates', DollarRateController::class)->only(['index', 'store', 'destroy'])->parameters(['dollar-rates' => 'dollarRate']);
    Route::apiResource('prices', PriceController::class)->only(['index', 'store', 'destroy']);
    Route::post('prices/{price}/confirm', [PriceController::class, 'confirm']);

    // الطلبات والعمولات
    Route::apiResource('requests', LeadController::class)->only(['index', 'update'])->parameters(['requests' => 'lead']);
    Route::apiResource('supplier-terms', SupplierTermsController::class)->only(['index', 'store', 'destroy'])->parameters(['supplier-terms' => 'supplierTerms']);

    // التطبيق
    Route::get('notifications', [BroadcastController::class, 'index']);
    Route::post('notifications', [BroadcastController::class, 'store']);
    Route::get('settings', [SettingsController::class, 'show']);
    Route::put('settings', [SettingsController::class, 'update']);

    // الدراسات
    Route::get('/', [StudyController::class, 'index']);
    Route::post('/', [StudyController::class, 'store']);
    Route::whereNumber('study')->group(function (): void {
        Route::get('{study}', [StudyController::class, 'show']);
        Route::put('{study}', [StudyController::class, 'update']);
        Route::delete('{study}', [StudyController::class, 'destroy']);
        Route::get('{study}/readiness', [StudyController::class, 'readiness']);
        Route::get('{study}/preview', [StudyController::class, 'preview']);
        Route::post('{study}/status', [StudyController::class, 'changeStatus']);
        Route::post('{study}/photo', [StudyController::class, 'storePhoto']);
        Route::post('{study}/start-project', [StudyController::class, 'startProject']);
        Route::get('{study}/projects', [StudyController::class, 'projects']);
    });
});
