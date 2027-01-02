<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use App\Modules\Clinic\Console\Commands\SendPatientNotificationsCommand;
use App\Modules\HR\Console\Commands\ExecuteEmployeeActionsCommand;
use App\Modules\HR\Console\Commands\RecordAutoAttendanceCommand;
use App\Modules\Kitchen\Console\Commands\InstallKitchenCommand;
use App\Modules\Loyalty\Console\Commands\DailyLoyaltyCommand;
use App\Modules\Loyalty\Console\Commands\InstallLoyaltyCommand;
use App\Modules\Projects\Console\Commands\InstallProjectsCommand;
use App\Modules\Shareholding\Console\Commands\InstallShareholdingCommand;
use App\Modules\Studies\Console\Commands\InstallStudiesCommand;
use App\Modules\Studies\Console\Commands\SendStudyNotificationsCommand;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class ModuleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::before(function ($user, $ability) {
            return ($user instanceof User && $user->hasRole('Super Admin')) ? true : null;
        });

        // 0. عزل توكنات حسابات المرضى عن مسارات الـ ERP والطاقم الطبي بدون أي استعلامات إضافية
        $this->configureSanctumTokenIsolation();

        // 2. تسجيل سياسات النظام الأساسي (Core)
        $this->registerCorePolicies();

        // 3. تسجيل سياسات الحسابات (Accounting)
        $this->registerAccountingPolicies();

        // 4. تسجيل سياسات الموارد البشرية (HR)
        $this->registerHrPolicies();

        // 5. تسجيل سياسات إدارة المخزون (Inventory)
        $this->registerInventoryPolicies();

        // 6. تسجيل سياسات المبيعات ونقاط البيع (Sales)
        $this->registerSalesPolicies();

        // 7. تسجيل سياسات موديول العيادات والأرشفة الطبية (Clinic)
        $this->registerClinicPolicies();

        // 7.1 المساهمون وتوزيع الأرباح (Shareholding)
        $this->registerShareholding();

        // 7.2 المشاريع ونصيب المشرفين (Projects)
        $this->registerProjects();

        // 7.3 الإنتاج: أقسام المطبخ والطباخون (Kitchen)
        $this->registerKitchen();

        // 7.4 ولاء العملاء (Loyalty)
        $this->registerLoyalty();

        // 7.5 دراسات الجدوى وتطبيقها العام (Studies)
        $this->registerStudies();

        // 8. تسجيل أوامر الكونسول (Console Commands)
        if ($this->app->runningInConsole()) {
            $this->commands([
                RecordAutoAttendanceCommand::class,
                ExecuteEmployeeActionsCommand::class,
                SendPatientNotificationsCommand::class,
                InstallShareholdingCommand::class,
                InstallProjectsCommand::class,
                InstallKitchenCommand::class,
                InstallLoyaltyCommand::class,
                DailyLoyaltyCommand::class,
                InstallStudiesCommand::class,
                SendStudyNotificationsCommand::class,
            ]);
        }

        $modulesPath = app_path('Modules');

        if (!File::exists($modulesPath)) {
            return;
        }

        $modules = File::directories($modulesPath);

        foreach ($modules as $module) {
            $this->loadModule(basename($module));
        }
    }

    /**
     * عزل توكنات Sanctum بين حسابات مرضى تطبيق العيادات ومستخدمي النظام والطاقم
     */
    protected function configureSanctumTokenIsolation(): void
    {
        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $accessToken, bool $isValid): bool {
            if (! $isValid) {
                return false;
            }

            $isPatientToken = $accessToken->tokenable_type === \App\Modules\Clinic\Models\PatientAccount::class;
            $isPatientRoute = request()->is('api/clinic/patient') || request()->is('api/clinic/patient/*');

            if ($isPatientToken) {
                return $isPatientRoute;
            }

            if ($isPatientRoute) {
                return false;
            }

            return true;
        });
    }

    /**
     * تسجيل سياسات موديول Core
     */
    protected function registerCorePolicies(): void
    {
        Gate::policy(\App\Modules\Core\Models\Partner::class, \App\Modules\Core\Policies\PartnerPolicy::class);
        Gate::policy(\App\Modules\Core\Models\Sequence::class, \App\Modules\Core\Policies\SequencePolicy::class);
    }

    /**
     * تسجيل سياسات موديول الحسابات بمسارات مباشرة ومدمجة
     */
    protected function registerAccountingPolicies(): void
    {
        Gate::policy(\App\Modules\Accounting\Models\Account::class, \App\Modules\Accounting\Policies\AccountPolicy::class);
        Gate::policy(\App\Modules\Accounting\Models\AccountMapping::class, \App\Modules\Accounting\Policies\AccountMappingPolicy::class);
        Gate::policy(\App\Modules\Accounting\Models\CostCenter::class, \App\Modules\Accounting\Policies\CostCenterPolicy::class);
        Gate::policy(\App\Modules\Accounting\Models\JournalEntry::class, \App\Modules\Accounting\Policies\JournalEntryPolicy::class);
        Gate::policy(\App\Modules\Accounting\Models\FiscalYear::class, \App\Modules\Accounting\Policies\FiscalYearPolicy::class);
        Gate::policy(\App\Modules\Accounting\Models\Currency::class, \App\Modules\Accounting\Policies\CurrencyPolicy::class);
        Gate::policy(\App\Modules\Accounting\Models\Box::class, \App\Modules\Accounting\Policies\BoxPolicy::class);
        Gate::policy(\App\Modules\Accounting\Models\BankAccount::class, \App\Modules\Accounting\Policies\BankAccountPolicy::class);
        Gate::policy(\App\Modules\Accounting\Models\Voucher::class, \App\Modules\Accounting\Policies\VoucherPolicy::class);
        Gate::policy(\App\Modules\Accounting\Models\Budget::class, \App\Modules\Accounting\Policies\BudgetPolicy::class);
    }

    /**
     * تسجيل سياسات موديول الموارد البشرية بمسارات مباشرة ومدمجة
     */
    protected function registerHrPolicies(): void
    {
        Gate::policy(\App\Modules\HR\Models\Department::class, \App\Modules\HR\Policies\DepartmentPolicy::class);
        Gate::policy(\App\Modules\HR\Models\Position::class, \App\Modules\HR\Policies\PositionPolicy::class);
        Gate::policy(\App\Modules\HR\Models\SalaryRule::class, \App\Modules\HR\Policies\SalaryRulePolicy::class);
        Gate::policy(\App\Modules\HR\Models\SalaryStructure::class, \App\Modules\HR\Policies\SalaryStructurePolicy::class);
        Gate::policy(\App\Modules\HR\Models\Employee::class, \App\Modules\HR\Policies\EmployeePolicy::class);
        Gate::policy(\App\Modules\HR\Models\Contract::class, \App\Modules\HR\Policies\ContractPolicy::class);
        Gate::policy(\App\Modules\HR\Models\PayrollBatch::class, \App\Modules\HR\Policies\PayrollPolicy::class);
        Gate::policy(\App\Modules\HR\Models\AttendanceLog::class, \App\Modules\HR\Policies\AttendanceLogPolicy::class);
        Gate::policy(\App\Modules\HR\Models\Shift::class, \App\Modules\HR\Policies\ShiftPolicy::class);
        Gate::policy(\App\Modules\HR\Models\LeaveRequest::class, \App\Modules\HR\Policies\LeaveRequestPolicy::class);
        Gate::policy(\App\Modules\HR\Models\LeaveType::class, \App\Modules\HR\Policies\LeaveTypePolicy::class);
        Gate::policy(\App\Modules\HR\Models\Loan::class, \App\Modules\HR\Policies\LoanPolicy::class);
        Gate::policy(\App\Modules\HR\Models\HrLeavePass::class, \App\Modules\HR\Policies\HrLeavePassPolicy::class);
        Gate::policy(\App\Modules\HR\Models\InternshipApplication::class, \App\Modules\HR\Policies\InternshipApplicationPolicy::class);
        Gate::policy(\App\Modules\HR\Models\ViolationType::class, \App\Modules\HR\Policies\ViolationTypePolicy::class);
        Gate::policy(\App\Modules\HR\Models\EmployeeDisciplinaryAction::class, \App\Modules\HR\Policies\EmployeeDisciplinaryActionPolicy::class);
        Gate::policy(\App\Modules\HR\Models\CustodyCategory::class, \App\Modules\HR\Policies\CustodyCategoryPolicy::class);
        Gate::policy(\App\Modules\HR\Models\Custody::class, \App\Modules\HR\Policies\CustodyPolicy::class);
        Gate::policy(\App\Modules\HR\Models\MonthlyAppraisal::class, \App\Modules\HR\Policies\MonthlyAppraisalPolicy::class);
        Gate::policy(\App\Modules\HR\Models\EmployeeAction::class, \App\Modules\HR\Policies\EmployeeActionPolicy::class);
    }

    /**
     * تسجيل سياسات موديول إدارة المخزون بمسارات مباشرة ومدمجة
     */
    protected function registerInventoryPolicies(): void
    {
        Gate::policy(\App\Modules\Inventory\Models\Unit::class, \App\Modules\Inventory\Policies\UnitPolicy::class);
        Gate::policy(\App\Modules\Inventory\Models\Category::class, \App\Modules\Inventory\Policies\CategoryPolicy::class);
        Gate::policy(\App\Modules\Inventory\Models\Warehouse::class, \App\Modules\Inventory\Policies\WarehousePolicy::class);
        Gate::policy(\App\Modules\Inventory\Models\WarehouseLocation::class, \App\Modules\Inventory\Policies\WarehouseLocationPolicy::class);
        Gate::policy(\App\Modules\Inventory\Models\Product::class, \App\Modules\Inventory\Policies\ProductPolicy::class);
        Gate::policy(\App\Modules\Inventory\Models\PriceList::class, \App\Modules\Inventory\Policies\PriceListPolicy::class);
        Gate::policy(\App\Modules\Inventory\Models\StockBatch::class, \App\Modules\Inventory\Policies\StockBatchPolicy::class);
        Gate::policy(\App\Modules\Inventory\Models\Transfer::class, \App\Modules\Inventory\Policies\TransferPolicy::class);
        Gate::policy(\App\Modules\Inventory\Models\Adjustment::class, \App\Modules\Inventory\Policies\AdjustmentPolicy::class);
        Gate::policy(\App\Modules\Inventory\Models\Bom::class, \App\Modules\Inventory\Policies\BomPolicy::class);
        Gate::policy(\App\Modules\Inventory\Models\ProductionOrder::class, \App\Modules\Inventory\Policies\ProductionOrderPolicy::class);
        Gate::policy(\App\Modules\Inventory\Policies\InventoryReportPolicy::class, \App\Modules\Inventory\Policies\InventoryReportPolicy::class);
    }

    /**
     * تسجيل سياسات موديول المبيعات ونقاط البيع
     */
    protected function registerSalesPolicies(): void
    {
        Gate::policy(\App\Modules\Sales\Models\PosTerminal::class, \App\Modules\Sales\Policies\PosTerminalPolicy::class);
        Gate::policy(\App\Modules\Sales\Models\PosTable::class, \App\Modules\Sales\Policies\PosTablePolicy::class);
        Gate::policy(\App\Modules\Sales\Models\PosShift::class, \App\Modules\Sales\Policies\PosShiftPolicy::class);
        Gate::policy(\App\Modules\Sales\Models\SalesInvoice::class, \App\Modules\Sales\Policies\SalesInvoicePolicy::class);
        Gate::policy(\App\Modules\Sales\Models\SalesInvoicePayment::class, \App\Modules\Sales\Policies\SalesInvoicePaymentPolicy::class);
    }

    /**
     * تسجيل سياسات موديول العيادات والأرشفة الطبية
     */
    protected function registerClinicPolicies(): void
    {
        Gate::policy(\App\Modules\Clinic\Models\MedicalCenter::class, \App\Modules\Clinic\Policies\MedicalCenterPolicy::class);
        Gate::policy(\App\Modules\Clinic\Models\Specialty::class, \App\Modules\Clinic\Policies\SpecialtyPolicy::class);
        Gate::policy(\App\Modules\Clinic\Models\MedicalTerm::class, \App\Modules\Clinic\Policies\MedicalTermPolicy::class);
        Gate::policy(\App\Modules\Clinic\Models\Doctor::class, \App\Modules\Clinic\Policies\DoctorPolicy::class);
        Gate::policy(\App\Modules\Clinic\Models\DoctorSchedule::class, \App\Modules\Clinic\Policies\DoctorSchedulePolicy::class);
        Gate::policy(\App\Modules\Clinic\Models\Patient::class, \App\Modules\Clinic\Policies\PatientPolicy::class);
        Gate::policy(\App\Modules\Clinic\Models\ClinicShift::class, \App\Modules\Clinic\Policies\ClinicShiftPolicy::class);
        Gate::policy(\App\Modules\Clinic\Models\Visit::class, \App\Modules\Clinic\Policies\VisitPolicy::class);
        Gate::policy(\App\Modules\Clinic\Models\MedicalRecord::class, \App\Modules\Clinic\Policies\MedicalRecordPolicy::class);
    }

    /**
     * تسجيل سياسات موديول المساهمين، وظهورهم في بحث السندات عند تفعيل الموديول
     */
    protected function registerShareholding(): void
    {
        Gate::policy(\App\Modules\Shareholding\Models\Member::class, \App\Modules\Shareholding\Policies\MemberPolicy::class);
        Gate::policy(\App\Modules\Shareholding\Models\ShareTerms::class, \App\Modules\Shareholding\Policies\ShareTermsPolicy::class);
        Gate::policy(\App\Modules\Shareholding\Models\ShareSubscription::class, \App\Modules\Shareholding\Policies\ShareSubscriptionPolicy::class);
        Gate::policy(\App\Modules\Shareholding\Models\MemberRequest::class, \App\Modules\Shareholding\Policies\MemberRequestPolicy::class);
        Gate::policy(\App\Modules\Shareholding\Models\SurplusPolicy::class, \App\Modules\Shareholding\Policies\SurplusPolicyPolicy::class);
        Gate::policy(\App\Modules\Shareholding\Models\SurplusDistribution::class, \App\Modules\Shareholding\Policies\SurplusDistributionPolicy::class);

        $this->app->afterResolving(
            \App\Modules\Accounting\Services\AccountPartySearchService::class,
            function (\App\Modules\Accounting\Services\AccountPartySearchService $search): void {
                if (config('shareholding.enabled')) {
                    $search->registerProvider($this->app->make(\App\Modules\Shareholding\Services\SearchProviders\MemberSearchProvider::class));
                }
            }
        );
    }

    /**
     * تسجيل سياسات موديول المشاريع، وفحص نصيب المشرفين قبل توزيع الفائض
     */
    protected function registerProjects(): void
    {
        Gate::policy(\App\Modules\Projects\Models\Project::class, \App\Modules\Projects\Policies\ProjectPolicy::class);
        Gate::policy(\App\Modules\Projects\Models\ProjectSettlement::class, \App\Modules\Projects\Policies\ProjectSettlementPolicy::class);

        $this->app->tag(
            [\App\Modules\Projects\Services\ProjectSurplusReadiness::class],
            \App\Modules\Accounting\Contracts\SurplusReadinessCheck::TAG
        );
    }

    /**
     * تسجيل سياسات موديول الإنتاج (أقسام المطبخ والطباخون)
     */
    protected function registerKitchen(): void
    {
        Gate::policy(\App\Modules\Kitchen\Models\KitchenSection::class, \App\Modules\Kitchen\Policies\KitchenSectionPolicy::class);
        Gate::policy(\App\Modules\Kitchen\Models\Cook::class, \App\Modules\Kitchen\Policies\CookPolicy::class);
        Gate::policy(\App\Modules\Kitchen\Models\KitchenShift::class, \App\Modules\Kitchen\Policies\KitchenShiftPolicy::class);
        Gate::policy(\App\Modules\Kitchen\Models\KitchenMovement::class, \App\Modules\Kitchen\Policies\KitchenMovementPolicy::class);
    }

    /**
     * تسجيل سياسات موديول ولاء العملاء، ومتابعة هاتف العميل العضو
     */
    protected function registerLoyalty(): void
    {
        Gate::policy(\App\Modules\Loyalty\Models\Member::class, \App\Modules\Loyalty\Policies\MemberPolicy::class);
        Gate::policy(\App\Modules\Loyalty\Models\Segment::class, \App\Modules\Loyalty\Policies\SegmentPolicy::class);
        Gate::policy(\App\Modules\Loyalty\Models\Offer::class, \App\Modules\Loyalty\Policies\OfferPolicy::class);
        Gate::policy(\App\Modules\Loyalty\Models\LoyaltySettings::class, \App\Modules\Loyalty\Policies\LoyaltySettingsPolicy::class);

        \App\Modules\Core\Models\Partner::observe(\App\Modules\Loyalty\Observers\MemberPartnerObserver::class);
    }

    /**
     * تسجيل سياسات موديول دراسات الجدوى
     */
    protected function registerStudies(): void
    {
        foreach ([
            \App\Modules\Studies\Models\Region::class,
            \App\Modules\Studies\Models\Item::class,
            \App\Modules\Studies\Models\DollarRate::class,
            \App\Modules\Studies\Models\Price::class,
        ] as $model) {
            Gate::policy($model, \App\Modules\Studies\Policies\PricePolicy::class);
        }

        Gate::policy(\App\Modules\Studies\Models\Study::class, \App\Modules\Studies\Policies\StudyPolicy::class);
        Gate::policy(\App\Modules\Studies\Models\Lead::class, \App\Modules\Studies\Policies\LeadPolicy::class);
        Gate::policy(\App\Modules\Studies\Models\SupplierTerms::class, \App\Modules\Studies\Policies\LeadPolicy::class);
        Gate::policy(\App\Modules\Studies\Models\Broadcast::class, \App\Modules\Studies\Policies\StudiesAppPolicy::class);
        Gate::policy(\App\Modules\Studies\Models\StudySettings::class, \App\Modules\Studies\Policies\StudiesAppPolicy::class);
    }

    /**
     * تحميل المكونات الديناميكية للموديول
     */
    protected function loadModule(string $moduleName): void
    {
        $modulePath = app_path("Modules/{$moduleName}");

        // Load Routes (API)
        $routesPath = File::exists($modulePath . '/Routes/api.php')
            ? $modulePath . '/Routes/api.php'
            : (File::exists($modulePath . '/routes/api.php') ? $modulePath . '/routes/api.php' : null);

        if ($routesPath) {
            Route::prefix('api')
                ->middleware('api')
                ->group($routesPath);
        }

        // Load Migrations
        if (File::exists($modulePath . '/Database/Migrations')) {
            $this->loadMigrationsFrom($modulePath . '/Database/Migrations');
        }
    }
}