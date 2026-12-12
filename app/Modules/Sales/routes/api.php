<?php

declare(strict_types=1);

use App\Modules\Sales\Http\Controllers\PosShiftController;
use App\Modules\Sales\Http\Controllers\PosTableController;
use App\Modules\Sales\Http\Controllers\PosTerminalController;
use App\Modules\Sales\Http\Controllers\SalesDashboardController;
use App\Modules\Sales\Http\Controllers\SalesInvoiceController;
use App\Modules\Sales\Http\Controllers\SalesInvoicePaymentController;
use App\Modules\Sales\Http\Controllers\SalesReturnController;
use App\Modules\Sales\Http\Controllers\SalesReturnPaymentController;
use Illuminate\Support\Facades\Route;

// رابط عام غير محمي بالمصادقة لاستعراض الفاتورة عبر UUID ومشاركتها للعميل عبر واتساب
Route::get('sales/invoices/public/{uuid}', [SalesInvoiceController::class, 'publicShow'])
    ->name('sales.invoices.public.show');

Route::middleware('auth:sanctum')
    ->prefix('sales')
    ->group(function () {

        // ===========================================
        // 0. لوحة التحكم والإحصائيات (Dashboard)
        // ===========================================
        Route::get('dashboard', [SalesDashboardController::class, 'index']);

        // ===========================================
        // 1. نقاط البيع وأجهزة الكاشير (POS Terminals)
        // ===========================================

        // نقاط البيع النشطة والمصرّح بها للمستخدم الحالي عند فتح الوردية
        Route::get('terminals/available', [PosTerminalController::class, 'available']);

        // كتالوج نقطة البيع (التصنيفات المسموحة والأصناف القابلة للبيع مع الرصيد والسعر المحسوب)
        Route::get('terminals/{posTerminal}/catalog', [PosTerminalController::class, 'catalog']);

        // البحث الفوري المعزول بالباركود أو السيريال أو الاسم وفق إعدادات نقطة البيع المقفولة من السيرفر
        Route::get('terminals/{posTerminal}/search', [PosTerminalController::class, 'search']);

        // طاولات نقطة البيع (قائمة حية بالإشغال + التوليد السريع بالجملة)
        Route::get('terminals/{posTerminal}/tables', [PosTableController::class, 'indexByTerminal']);
        Route::post('terminals/{posTerminal}/tables/bulk-generate', [PosTableController::class, 'bulkGenerate']);

        // إدارة نقاط البيع وأجهزة الكاشير
        Route::apiResource('terminals', PosTerminalController::class)
            ->parameters(['terminals' => 'posTerminal']);

        // ===========================================
        // 1.5 طاولات المطاعم ونقاط البيع (POS Tables)
        // ===========================================
        Route::post('tables/{posTable}/assign-order', [PosTableController::class, 'assignOrder']);
        Route::post('tables/{posTable}/transfer', [PosTableController::class, 'transfer']);
        Route::apiResource('tables', PosTableController::class)
            ->except(['index'])
            ->parameters(['tables' => 'posTable']);

        // ===========================================
        // 2. ورديات وجلسات نقاط البيع والكاشير (POS Shifts)
        // ===========================================

        // الاستعلام عن الوردية المفتوحة حالياً للمستخدم المسجل
        Route::get('shifts/current', [PosShiftController::class, 'current']);

        // فحص ومطابقة مبالغ وفروقات الوردية
        Route::get('shifts/{posShift}/reconcile', [PosShiftController::class, 'reconcile']);

        // تفصيل مبيعات الوردية حسب التصنيف والأصناف لتقارير الإقفال
        Route::get('shifts/{posShift}/sales-breakdown', [PosShiftController::class, 'salesBreakdown']);

        // إغلاق جلسة الوردية وتسوية النقد الفعلي
        Route::post('shifts/{posShift}/close', [PosShiftController::class, 'close']);

        // إدارة ورديات نقاط البيع
        Route::apiResource('shifts', PosShiftController::class)
            ->parameters(['shifts' => 'posShift']);

        // ===========================================
        // 3. فواتير المبيعات (Sales Invoices)
        // ===========================================

        // نقطة بيع الكاشير السريعة: حفظ وتأكيد وترحيل فوري في خطوة واحدة
        Route::post('invoices/pos', [SalesInvoiceController::class, 'posCheckout']);

        // تأكيد واعتماد فاتورة المبيعات
        Route::post('invoices/{salesInvoice}/confirm', [SalesInvoiceController::class, 'confirm']);

        // الترحيل المحاسبي وتوليد حركة الخصم المخزني والقيود المالية
        Route::post('invoices/{salesInvoice}/post', [SalesInvoiceController::class, 'post']);

        // إلغاء الفاتورة وعكس الأثر المالي والمخزني
        Route::post('invoices/{salesInvoice}/cancel', [SalesInvoiceController::class, 'cancel']);

        // إدارة فواتير المبيعات
        Route::apiResource('invoices', SalesInvoiceController::class)
            ->parameters(['invoices' => 'salesInvoice']);

        // ===========================================
        // 4. مدفوعات وتحصيلات الفواتير (Sales Invoice Payments)
        // ===========================================

        // إدارة سندات تحصيل وقبض مبيعات الفواتير
        Route::apiResource('payments', SalesInvoicePaymentController::class)
            ->parameters(['payments' => 'payment']);

        // ===========================================
        // 5. مرتجعات المبيعات والإشعارات الدائنة (Sales Returns)
        // ===========================================

        // تأكيد واعتماد مرتجع المبيعات
        Route::post('returns/{salesReturn}/confirm', [SalesReturnController::class, 'confirm']);

        // ترحيل المرتجع وعكس القيود المالية وإعادة البضاعة السليمة للمخزن
        Route::post('returns/{salesReturn}/post', [SalesReturnController::class, 'post']);

        // إلغاء المرتجع وعكس الحركات المخزنية والقيود
        Route::post('returns/{salesReturn}/cancel', [SalesReturnController::class, 'cancel']);

        // إدارة مرتجعات المبيعات
        Route::apiResource('returns', SalesReturnController::class)
            ->parameters(['returns' => 'salesReturn']);

        // ===========================================
        // 6. سندات استرداد مبالغ المرتجعات (Sales Return Payments)
        // ===========================================

        // إدارة سندات صرف ورد الأموال للمرتجعات
        Route::apiResource('return-payments', SalesReturnPaymentController::class)
            ->parameters(['return-payments' => 'payment']);

    });