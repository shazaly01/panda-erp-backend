<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Accounting\Http\Controllers\AccountingDashboardController;
use App\Modules\Accounting\Http\Controllers\AccountController;
use App\Modules\Accounting\Http\Controllers\CostCenterController;
use App\Modules\Accounting\Http\Controllers\JournalEntryController;
use App\Modules\Accounting\Http\Controllers\FiscalYearController;
use App\Modules\Accounting\Http\Controllers\ReportController;
use App\Modules\Accounting\Http\Controllers\AccountMappingController;

// --- استدعاءات المتحكمات الجديدة (Treasury) ---
use App\Modules\Accounting\Http\Controllers\CurrencyController;
use App\Modules\Accounting\Http\Controllers\BoxController;
use App\Modules\Accounting\Http\Controllers\BankAccountController;
use App\Modules\Accounting\Http\Controllers\VoucherController;
use App\Modules\Accounting\Http\Controllers\AccountPartySearchController;
use App\Modules\Accounting\Http\Controllers\BudgetController;

Route::middleware('auth:sanctum')
    ->prefix('accounting')
    ->group(function () {

    // ===========================================
    // 0. لوحة التحكم والإحصائيات (Dashboard)
    // ===========================================
    Route::get('dashboard', [AccountingDashboardController::class, 'index']);

    // ===========================================
    // 1. البيانات الأساسية (Master Data)
    // ===========================================
    Route::get('accounts/types', [AccountController::class, 'getTypes']);
    Route::get('accounts/suggest-code', [AccountController::class, 'suggestCode']);
    Route::apiResource('accounts', AccountController::class);
    Route::apiResource('cost-centers', CostCenterController::class);
    Route::get('fiscal-years/check-status', [FiscalYearController::class, 'checkStatus']);
    Route::apiResource('fiscal-years', FiscalYearController::class);

    // --- البحث الموحد في الحسابات والأطراف المساعدة ---
    Route::get('parties/search', [AccountPartySearchController::class, 'search']);
    Route::get('parties/types', [AccountPartySearchController::class, 'types']);
    Route::get('parties/open-documents', [AccountPartySearchController::class, 'openDocuments']);

    // ===========================================
    // 2. إدارة النقدية (Treasury)
    // ===========================================

    // العملات
    Route::apiResource('currencies', CurrencyController::class);

    // الخزائن (Boxes)
    Route::apiResource('boxes', BoxController::class);

    // الحسابات البنكية
    Route::apiResource('bank-accounts', BankAccountController::class);

    // ===========================================
    // 3. العمليات (Transactions)
    // ===========================================
    Route::apiResource('journal-entries', JournalEntryController::class);
    // رابط الترحيل (Posting)
    Route::post('journal-entries/{journal_entry}/post', [JournalEntryController::class, 'post']);

    // ===========================================
    // 4. التقارير (Reports)
    // ===========================================
    Route::prefix('reports')->group(function () {
       Route::get('account-statement', [ReportController::class, 'getAccountStatement']);
       Route::get('subledger-balances', [ReportController::class, 'getSubledgerBalances']);
       Route::get('trial-balance', [ReportController::class, 'getTrialBalance']);
       Route::get('income-statement', [ReportController::class, 'getIncomeStatement']);
       Route::get('income-statement/by-cost-center', [ReportController::class, 'getIncomeStatementByCostCenter']);
       Route::get('balance-sheet', [ReportController::class, 'getBalanceSheet']);
    });

    // ===========================================
    // 5. الإعدادات (Settings)
    // ===========================================
    Route::get('account-mappings', [AccountMappingController::class, 'index']);
    Route::post('account-mappings', [AccountMappingController::class, 'store']);
    Route::get('account-mappings/candidates', [AccountMappingController::class, 'candidates']);
    Route::put('account-mappings/{id}', [AccountMappingController::class, 'update']);
    Route::delete('account-mappings/{id}', [AccountMappingController::class, 'destroy']);
    Route::get('account-mappings/allowed-accounts/{key}', [AccountMappingController::class, 'allowedAccounts']);

    // 1. العمليات الأساسية (CRUD)
    Route::apiResource('vouchers', VoucherController::class);

    // 2. العمليات الإضافية (Actions)
    // ترحيل السند
    Route::post('vouchers/{voucher}/post', [VoucherController::class, 'post']);

    // إلغاء ترحيل السند (حذف القيد وإعادته لمسودة)
    Route::post('vouchers/{voucher}/unpost', [VoucherController::class, 'unpost']);

    // اعتماد السند
    Route::post('vouchers/{voucher}/approve', [VoucherController::class, 'approve']);

    // ===========================================
    // 6. الموازنات التقديرية (Budgets)
    // ===========================================
    Route::apiResource('budgets', BudgetController::class);
    Route::post('budgets/{budget}/approve', [BudgetController::class, 'approve']);
    Route::post('budgets/{budget}/activate', [BudgetController::class, 'activate']);
    Route::post('budgets/{budget}/close', [BudgetController::class, 'close']);
    Route::get('budgets/{budget}/variance-report', [BudgetController::class, 'varianceReport']);

});