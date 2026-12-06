<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            // 1. الصلاحيات والمستخدمين
            PermissionSeeder::class,
            \App\Modules\Accounting\Database\Seeders\AccountingPermissionsSeeder::class,
            \App\Modules\Inventory\Database\Seeders\InventoryPermissionsSeeder::class,
            \App\Modules\Purchasing\Database\Seeders\PurchasingPermissionsSeeder::class,
            \App\Modules\Sales\Database\Seeders\SalesPermissionsSeeder::class,
            UserSeeder::class,

            // 2. الإعدادات الأساسية (تسلسل الأرقام)
            CoreConfigurationSeeder::class,

            // ==========================================
            // 3. التأسيس المحاسبي للموارد البشرية والـ ERP
            // ==========================================

            // أ. إنشاء شجرة الحسابات أولاً (الأساس)
            \App\Modules\Accounting\Database\Seeders\ChartOfAccountsSeeder::class,

            // ب. ربط قواعد الرواتب والعمليات بالحسابات (يعتمد على الخطوة السابقة)
            \App\Modules\Accounting\Database\Seeders\AccountMappingSeeder::class,

            // ✨ تعديل: تحويل hr إلى HR الكبيرة لتتوافق مع السيرفر الحقيقي ✨
            \App\Modules\HR\Database\Seeders\HRPermissionsSeeder::class,

            \App\Modules\HR\Database\Seeders\SalaryRulesSeeder::class,

            \App\Modules\HR\Database\Seeders\SalaryStructureSeeder::class,

            \App\Modules\HR\Database\Seeders\ShiftSeeder::class,

            \App\Modules\HR\Database\Seeders\WorkingScheduleSeeder::class,

            \App\Modules\HR\Database\Seeders\ViolationTypeSeeder::class,
        ]);

        // 4. تحديث صلاحيات دور Admin ليشمل كافة صلاحيات جميع الموديولات
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $adminRole = Role::where('name', 'Admin')->where('guard_name', 'api')->first();
        if ($adminRole) {
            $adminRole->syncPermissions(Permission::where('guard_name', 'api')->get());
        }
    }
}