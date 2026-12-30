<?php

use Illuminate\Support\Facades\Route;

// --- استيراد المتحكمات (Controllers) ---
use App\Modules\HR\Http\Controllers\DepartmentController;
use App\Modules\HR\Http\Controllers\PositionController;
use App\Modules\HR\Http\Controllers\EmployeeActionController;
use App\Modules\HR\Http\Controllers\EmployeeController;
use App\Modules\HR\Http\Controllers\ContractController;
use App\Modules\HR\Http\Controllers\SalaryRuleController;
use App\Modules\HR\Http\Controllers\SalaryStructureController;
use App\Modules\HR\Http\Controllers\PayrollController;
use App\Modules\HR\Http\Controllers\LeaveRequestController;
use App\Modules\HR\Http\Controllers\LoanController;
use App\Modules\HR\Http\Controllers\CustodyController;
use App\Modules\HR\Http\Controllers\CustodyCategoryController;
use App\Modules\HR\Http\Controllers\AttendanceLogController;
use App\Modules\HR\Http\Controllers\ManagerAttendanceController;
use App\Modules\HR\Http\Controllers\PayrollInputController;
use App\Modules\HR\Http\Controllers\ShiftController;
use App\Modules\HR\Http\Controllers\OvertimePolicyController;
use App\Modules\HR\Http\Controllers\PayGroupController;
use App\Modules\HR\Http\Controllers\PayPeriodController;
use App\Modules\HR\Http\Controllers\ViolationTypeController;
use App\Modules\HR\Http\Controllers\EmployeeDisciplinaryActionController;
use App\Modules\HR\Http\Controllers\AppraisalController;
use App\Modules\HR\Http\Controllers\TeamRatingController;

// 🌟 المتحكمات الجديدة الخاصة بمعمارية الجدولة
use App\Modules\HR\Http\Controllers\WorkingScheduleController;
use App\Modules\HR\Http\Controllers\CalendarExceptionController;
use App\Modules\HR\Http\Controllers\ShiftOverrideController;
use App\Modules\HR\Http\Controllers\InternetVoucherController;

use App\Modules\HR\Http\Controllers\Reports\AttendanceReportController;
use App\Modules\HR\Http\Controllers\Reports\EmployeeDetailedAttendanceReportController;
use App\Modules\HR\Http\Controllers\Reports\DepartmentMonthlyAttendanceReportController;
use App\Modules\HR\Http\Controllers\LeavePassController;
use App\Modules\HR\Http\Controllers\VisitorController;
use App\Modules\HR\Http\Controllers\PublicInternshipController;
use App\Modules\HR\Http\Controllers\InternshipDashboardController;
use App\Modules\HR\Http\Controllers\HRDashboardController;
use App\Modules\HR\Http\Controllers\LeaveBalanceController;
use App\Modules\HR\Http\Controllers\LeaveTypeController;
use App\Modules\HR\Http\Controllers\MyRequestsController;

/*
|--------------------------------------------------------------------------
| HR Module API Routes
|--------------------------------------------------------------------------
*/

// =========================================================================
// المسارات العامة والمستقلة (Public Routes - لا تتطلب تسجيل دخول مسبق)
// =========================================================================
Route::post('hr/visitors/public-register', [VisitorController::class, 'publicStore']);
Route::get('hr/visitors/search-hosts', [VisitorController::class, 'searchHosts']);
Route::get('hr/visitors/check-status/{token}', [\App\Modules\HR\Http\Controllers\VisitorController::class, 'checkStatus']);

Route::get('hr/internship/registration-status', [PublicInternshipController::class, 'registrationStatus'])->middleware('throttle:30,1');
Route::post('hr/internship/apply', [PublicInternshipController::class, 'store'])->middleware('throttle:5,1');
Route::post('hr/internship/track', [PublicInternshipController::class, 'track'])->middleware('throttle:10,1');
Route::post('hr/internship/update/{id}', [PublicInternshipController::class, 'update'])->middleware('throttle:5,1');

// 🌟 المسار العام الجديد: كشف الحضور والانصراف المفصل للموظف (رابط خارجي مستقل)
Route::get('hr/public/employee-detailed-attendance', EmployeeDetailedAttendanceReportController::class)
    ->middleware('throttle:60,1');

// =========================================================================
// مسارات لوحة التحكم المحمية (Protected HR Admin Routes)
// =========================================================================
Route::middleware('auth:sanctum')
    ->prefix('hr') // 🌟 القفل والمفتاح: هذه البادئة تجعل الروابط تطابق طلبات الـ Vue Service
    ->group(function () {

    // ===========================================
    // 0. لوحة التحكم والإحصائيات (Dashboard)
    // ===========================================
    Route::get('dashboard', [HRDashboardController::class, 'index']);

    // ===========================================
    // 1. الهيكل التنظيمي (Organizational Structure)
    // ===========================================
    Route::apiResource('departments', DepartmentController::class);
    Route::apiResource('positions', PositionController::class);

    // ===========================================
    // 2. شؤون الموظفين (Employee Management)
    // ===========================================
    // 🌟 المسار الجديد: كشف الحساب المالي للموظف (يجب أن يكون قبل apiResource لتجنب تداخل الروابط)
    Route::get('employees/{id}/financial-statement', [EmployeeController::class, 'getFinancialStatement']);

    Route::apiResource('employees', EmployeeController::class);

    // الإجراءات الوظيفية: النقل والترقية وإنهاء الخدمة والعودة إليها
    Route::get('employees/{employee}/actions', [EmployeeActionController::class, 'history']);
    Route::post('employees/{employee}/actions', [EmployeeActionController::class, 'store']);
    Route::get('employees/{employee}/actions/context', [EmployeeActionController::class, 'context']);
    Route::get('employee-actions', [EmployeeActionController::class, 'index']);
    Route::get('employee-actions/{employeeAction}', [EmployeeActionController::class, 'show']);
    Route::post('employee-actions/{employeeAction}/approve', [EmployeeActionController::class, 'approve']);
    Route::post('employee-actions/{employeeAction}/reject', [EmployeeActionController::class, 'reject']);
    Route::post('employee-actions/{employeeAction}/execute', [EmployeeActionController::class, 'execute']);
    Route::post('employee-actions/{employeeAction}/cancel', [EmployeeActionController::class, 'cancel']);

    // -------------------------------------------
    // إدارة المتدربين وطلبات التوظيف والتحويلات (Internship & Recruitment Management)
    // -------------------------------------------
    Route::get('internship-applications', [InternshipDashboardController::class, 'index']);
    Route::post('internship-applications/manual', [InternshipDashboardController::class, 'storeManual']);
    Route::get('internship-applications/active-interns', [InternshipDashboardController::class, 'activeInterns']);
    Route::get('internship-applications/completed-interns', [InternshipDashboardController::class, 'completedInterns']);
    // جلب وتبديل حالة التقديم الحالية (مفتوح / مغلق) للتدريب والتوظيف
    Route::get('internship-applications/registration-status', [InternshipDashboardController::class, 'getRegistrationStatus']);
    Route::post('internship-applications/toggle-registration-status', [InternshipDashboardController::class, 'toggleRegistrationStatus']);
    Route::post('internship-applications/{id}/interview', [InternshipDashboardController::class, 'scheduleInterview']);
    Route::put('internship-applications/{id}/update-dates', [InternshipDashboardController::class, 'updateDates']);
    Route::post('internship-applications/{id}/approve', [InternshipDashboardController::class, 'approve']);
    Route::post('internship-applications/{id}/reject', [InternshipDashboardController::class, 'reject']);
    Route::post('internship-applications/{id}/convert', [InternshipDashboardController::class, 'convert']);

    // ملاحظة: تم تفعيل الـ update للعقود كما طلبتم سابقاً
    Route::post('contracts/{contract}/terminate', [ContractController::class, 'terminate']);
    Route::get('contracts/available-employees', [ContractController::class, 'availableEmployees']);
    Route::apiResource('contracts', ContractController::class);

    // ===========================================
    // 3. إعدادات الرواتب واللوائح (Payroll & Disciplinary Settings)
    // ===========================================
    Route::apiResource('salary-rules', SalaryRuleController::class)
        ->parameters(['salary-rules' => 'salary_rule']);

    Route::apiResource('salary-structures', SalaryStructureController::class)
        ->parameters(['salary-structures' => 'salary_structure']);

    Route::apiResource('overtime-policies', OvertimePolicyController::class)
        ->parameters(['overtime-policies' => 'overtime_policy']);

    Route::apiResource('pay-groups', PayGroupController::class);
    Route::post('pay-periods/generate', [PayPeriodController::class, 'generate']);
    Route::apiResource('pay-periods', PayPeriodController::class);

    // لوائح المخالفات وسلالم التدرج العقابي
    Route::apiResource('violation-types', ViolationTypeController::class)
        ->parameters(['violation-types' => 'violation_type']);

    // ===========================================
    // 4. العمليات والخدمة الذاتية (Operations & Self-Service)
    // ===========================================

    // الإجازات
    Route::get('my-requests', MyRequestsController::class);
    Route::apiResource('leave-types', LeaveTypeController::class)->parameters(['leave-types' => 'leave_type']);
    Route::get('leave-balances', [LeaveBalanceController::class, 'index']);
    Route::put('leave-balances', [LeaveBalanceController::class, 'update']);
    Route::get('leave-requests/{leave_request}/review', [LeaveRequestController::class, 'review']);
    Route::post('leave-requests/{leave_request}/approve', [LeaveRequestController::class, 'approve']);
    Route::post('leave-requests/{leave_request}/reject', [LeaveRequestController::class, 'reject']);
    Route::post('leave-requests/{leave_request}/cancel', [LeaveRequestController::class, 'cancel']);
    Route::post('leave-requests/{leave_request}/return', [LeaveRequestController::class, 'returnEarly']);
    Route::apiResource('leave-requests', LeaveRequestController::class);

    // السلف والعهد
    Route::post('loans/{loan}/approve', [LoanController::class, 'approve']);
    Route::post('loans/{loan}/reject', [LoanController::class, 'reject']);
    Route::post('loans/{loan}/mark-as-paid', [LoanController::class, 'markAsPaid']);
    Route::apiResource('loans', LoanController::class);

    // العهد العينية (الآلات والمعدات والأجهزة)
    Route::apiResource('custody-categories', CustodyCategoryController::class)
        ->parameters(['custody-categories' => 'custody_category']);
    Route::get('custodies/summary', [CustodyController::class, 'summary']);
    Route::post('custodies/from-purchase-issue', [CustodyController::class, 'createFromPurchaseIssue']);
    Route::get('employees/{employeeId}/custody-clearance', [CustodyController::class, 'employeeClearance']);
    Route::post('employees/{employee}/custodies/assign', [CustodyController::class, 'assignToEmployee']);
    Route::post('employees/{employee}/custodies/receive', [CustodyController::class, 'receiveFromEmployee']);
    Route::post('custodies/{custody}/quantity', [CustodyController::class, 'adjustQuantity']);
    Route::post('custodies/{custody}/assign', [CustodyController::class, 'assign']);
    Route::post('custodies/{custody}/assign-many', [CustodyController::class, 'assignToMany']);
    Route::post('custodies/{custody}/receive', [CustodyController::class, 'receive']);
    Route::post('custodies/{custody}/return',[CustodyController::class, 'returnFromEmployee']);
    Route::post('custodies/{custody}/transfer', [CustodyController::class, 'transfer']);
    Route::post('custodies/{custody}/maintenance-in', [CustodyController::class, 'sendToMaintenance']);
    Route::post('custodies/{custody}/maintenance-out', [CustodyController::class, 'returnFromMaintenance']);
    Route::post('custodies/{custody}/mark-damaged', [CustodyController::class, 'markAsDamaged']);
    Route::post('custodies/{custody}/mark-lost', [CustodyController::class, 'markAsLost']);
    Route::post('custodies/{custody}/retire', [CustodyController::class, 'retire']);
    Route::apiResource('custodies', CustodyController::class);

    // -------------------------------------------
    // الجدولة والورديات (Scheduling & Shifts)
    // -------------------------------------------
    // إدارة الورديات الأساسية
    Route::apiResource('shifts', ShiftController::class);

    // قوالب الجدولة (تحديد دورات العمل)
    Route::apiResource('working-schedules', WorkingScheduleController::class);

    // الاستثناءات التقويمية (الطوارئ والعطلات الرسمية)
    Route::apiResource('calendar-exceptions', CalendarExceptionController::class);

    Route::apiResource('shift-overrides', ShiftOverrideController::class);
    // -------------------------------------------

    // الحضور والانصراف
    Route::apiResource('attendance-logs', AttendanceLogController::class);
    Route::post('attendance-logs/scan', [AttendanceLogController::class, 'scanBarcode']);
    Route::get('reports/attendance-summary', AttendanceReportController::class);
    Route::get('reports/employee-detailed-attendance', EmployeeDetailedAttendanceReportController::class);
    Route::get('reports/department-monthly-attendance', DepartmentMonthlyAttendanceReportController::class);

    Route::prefix('team-attendance')->name('team_attendance.')->group(function () {
        Route::get('/', [ManagerAttendanceController::class, 'index'])->name('index');
        Route::post('/override', [ManagerAttendanceController::class, 'override'])->name('override');
    });

    Route::get('leave-passes/emergency-muster', [LeavePassController::class, 'emergencyMusterList']);

    // 🛡️ [المسار المستحدث والمنسي] المسح المؤتمت والذكي لقارئ الـ QR والـ Barcode عند البوابة الخارجية للأمن
    Route::post('leave-passes/scan-gate-code', [LeavePassController::class, 'scanGateCode']);

    // حركات الاعتماد اليدوي للمشرفين والضغط البصري للحرس
    Route::post('leave-passes/{leave_pass}/approve', [LeavePassController::class, 'approve']);
    Route::post('leave-passes/{leave_pass}/gate-check', [LeavePassController::class, 'gateCheck']);

    // العمليات القياسية (CRUD) للأذونات
    Route::apiResource('leave-passes', LeavePassController::class);

    // المدخلات المالية المتغيرة (حوافز/خصومات)
    Route::apiResource('payroll-inputs', PayrollInputController::class);

    // سجل المخالفات والجزاءات التأديبية
    Route::post('disciplinary-actions/preview-escalation', [EmployeeDisciplinaryActionController::class, 'previewEscalation']);
    Route::post('disciplinary-actions/{disciplinary_action}/approve', [EmployeeDisciplinaryActionController::class, 'approve']);
    Route::post('disciplinary-actions/{disciplinary_action}/cancel', [EmployeeDisciplinaryActionController::class, 'cancel']);
    Route::apiResource('disciplinary-actions', EmployeeDisciplinaryActionController::class)
        ->parameters(['disciplinary-actions' => 'disciplinary_action'])
        ->except(['update']);

    // تقييم الأداء: تقييم الفريق (يومي وشهري)، ونتائج الشهر وإقفاله، والإعداد
    Route::prefix('appraisals')->name('hr.appraisals.')->group(function () {
        Route::get('team', [TeamRatingController::class, 'context'])->name('team');
        Route::get('team/day', [TeamRatingController::class, 'day'])->name('team.day');
        Route::post('team/day', [TeamRatingController::class, 'saveDay'])->name('team.day.save');
        Route::get('team/month', [TeamRatingController::class, 'month'])->name('team.month');
        Route::post('team/month', [TeamRatingController::class, 'saveMonth'])->name('team.month.save');

        Route::get('policy', [AppraisalController::class, 'policy'])->name('policy');
        Route::put('policy', [AppraisalController::class, 'updatePolicy'])->name('policy.update');

        Route::get('/', [AppraisalController::class, 'index'])->name('index');
        Route::post('close', [AppraisalController::class, 'close'])->name('close');
        Route::get('employees/{employee}', [AppraisalController::class, 'show'])->name('show');
        Route::get('employees/{employee}/history', [AppraisalController::class, 'history'])->name('history');
        Route::post('employees/{employee}/reopen', [AppraisalController::class, 'reopen'])->name('reopen');
    });

    // -------------------------------------------
    // أكواد الإنترنت (Internet Vouchers)
    // -------------------------------------------
    Route::prefix('internet-vouchers')->group(function () {
        Route::get('/', [InternetVoucherController::class, 'index']);
        Route::post('/import', [InternetVoucherController::class, 'import']);
        Route::post('/assign-manually', [InternetVoucherController::class, 'assignManually']);
    });

    // ===========================================
    // 5. معالجة الرواتب (Payroll Processing)
    // ===========================================
    // 🌟 تم تجميع كل مسارات الرواتب في Group واحد لترتيب الكود
    Route::prefix('payroll')->name('payroll.')->group(function () {

        // مسار التهيئة التلقائية للشهر الحالي أو المسير الجاري تعديله
        Route::get('initialize', [PayrollController::class, 'initialize'])
            ->middleware('can:hr.payroll.view');

        // مسارات الاستعلامات والجلب
        Route::get('batches', [PayrollController::class, 'getBatches']);
        Route::get('eligible-employees', [PayrollController::class, 'getEligibleEmployees'])
            ->middleware('can:hr.payroll.view');
        Route::post('summary', [PayrollController::class, 'getSummary']);
        Route::get('processed-employees', [PayrollController::class, 'getProcessedEmployees']);
        Route::get('batches/{batchId}/export-bank', [PayrollController::class, 'exportBankFile']);
        Route::get('batches/{batchId}/export-cash', [PayrollController::class, 'exportCashSheet']);

        // معاينة الراتب (Preview)
        Route::post('preview', [PayrollController::class, 'preview'])
            ->middleware('can:hr.payroll.view');

        // اعتماد وترحيل الرواتب أو تحديث مسير قائم (Post / Update Batch)
        Route::post('post-batch', [PayrollController::class, 'postBatch'])
            ->middleware('can:hr.payroll.post');

        // تسجيل وترحيل الصرف المحاسبي المباشر من داخل المسير (بنك/خزينة)
        Route::post('batches/{batchId}/disburse', [PayrollController::class, 'disburseBatch'])
            ->middleware('can:hr.payroll.post');

        // إلغاء والتراجع عن مسير الرواتب المعتمد وعكس القيد المحاسبي (Rollback Batch)
        Route::post('batches/{batchId}/rollback', [PayrollController::class, 'rollbackBatch'])
            ->middleware('can:hr.payroll.post');
    });

    // ===========================================
    // 6. إدارة الزوار وبوابات الأمن (Visitor Management)
    // ===========================================
    Route::apiResource('visitors', VisitorController::class);
    Route::post('visitors/gate/check-in', [VisitorController::class, 'checkIn']);
    Route::post('visitors/gate/check-out', [VisitorController::class, 'checkOut']);

});