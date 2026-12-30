<?php

declare(strict_types=1);

namespace App\Modules\HR\Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class HRPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $guardName = 'api';
        $moduleKey = 'hr';
        $moduleDisplayName = 'الموارد البشرية';

        $permissionsData = [
            'dashboard' => [
                'title' => 'لوحة تحكم وإحصائيات الموارد البشرية',
                'actions' => ['view' => 'رؤية الإحصائيات ولوحة التحكم'],
            ],
            'departments' => [
                'title' => 'الإدارات والأقسام',
                'actions' => ['view' => 'عرض', 'create' => 'إضافة', 'update' => 'تعديل', 'delete' => 'حذف'],
            ],
            'positions' => [
                'title' => 'الوظائف والمهن',
                'actions' => ['view' => 'عرض', 'create' => 'إضافة', 'update' => 'تعديل', 'delete' => 'حذف'],
            ],
            'employees' => [
                'title' => 'ملفات الموظفين والمتدربين',
                'actions' => [
                    'view' => 'عرض',
                    'create' => 'إضافة',
                    'update' => 'تعديل',
                    'delete' => 'حذف',
                    'convert' => 'تثبيت متدرب كموظف دائم',
                ],
            ],
            'employee_actions' => [
                'title' => 'الإجراءات الوظيفية (نقل، ترقية، إنهاء خدمة)',
                'actions' => [
                    'view' => 'عرض',
                    'create' => 'تسجيل قرار',
                    'approve' => 'اعتماد القرارات وإلغاؤها',
                ],
            ],
            'internship_applications' => [
                'title' => 'إدارة برنامج وطلبات التدريب والتوظيف',
                'actions' => [
                    'view_pending' => 'عرض طلبات التقديم المعلقة',
                    'view_active' => 'عرض المتدربين النشطين',
                    'view_completed' => 'عرض المتدربين المنتهية فترتهم',
                    'view_rejected' => 'عرض الطلبات المرفوضة',
                    'create' => 'إدخال طلب تدريب أو توظيف يدوياً',
                    'interview' => 'جدولة وإدارة المعاينة',
                    'toggle_status' => 'فتح وقفل استقبال طلبات التدريب والتوظيف',
                    'approve' => 'اعتماد وقبول المتقدم للتدريب',
                    'reject' => 'رفض الطلب',
                    'delete' => 'حذف الطلب',
                ],
            ],
            'contracts' => [
                'title' => 'العقود والتوظيف',
                'actions' => ['view' => 'عرض', 'manage' => 'إدارة كاملة'],
            ],
            'payroll' => [
                'title' => 'الرواتب والأجور',
                'actions' => ['view' => 'عرض', 'post' => 'ترحيل مالي'],
            ],
            'settings' => [
                'title' => 'إعدادات الموارد البشرية',
                'actions' => ['manage' => 'إدارة كاملة'],
            ],
            'violation_types' => [
                'title' => 'لوائح المخالفات وسلالم الجزاءات',
                'actions' => [
                    'view' => 'عرض',
                    'create' => 'إضافة',
                    'update' => 'تعديل',
                    'delete' => 'حذف',
                ],
            ],
            'disciplinary_actions' => [
                'title' => 'سجل المخالفات والجزاءات التأديبية',
                'actions' => [
                    'view' => 'عرض',
                    'create' => 'تسجيل مخالفة',
                    'approve' => 'اعتماد وتنفيذ الجزاء',
                    'cancel' => 'إلغاء الجزاء',
                    'delete' => 'حذف',
                ],
            ],
            'appraisals' => [
                'title' => 'تقييم الأداء',
                'actions' => [
                    'rate' => 'تقييم الفريق (للمشرف والمدير)',
                    'view' => 'عرض نتائج الموظفين',
                    'manage' => 'الإعداد وإقفال الشهر والتقييم نيابة عن المشرف',
                ],
            ],
            'shifts' => [
                'title' => 'الورديات وساعات العمل',
                'actions' => ['view' => 'عرض', 'create' => 'إضافة', 'update' => 'تعديل', 'delete' => 'حذف'],
            ],
            'working_schedules' => [
                'title' => 'جداول العمل الأسبوعية',
                'actions' => ['view' => 'عرض', 'create' => 'إضافة', 'update' => 'تعديل', 'delete' => 'حذف'],
            ],
            'calendar_exceptions' => [
                'title' => 'العطلات والإجازات الرسمية',
                'actions' => ['view' => 'عرض', 'create' => 'إضافة', 'update' => 'تعديل', 'delete' => 'حذف'],
            ],
            'shift_overrides' => [
                'title' => 'تجاوزات الورديات',
                'actions' => ['view' => 'عرض', 'create' => 'إضافة', 'update' => 'تعديل', 'delete' => 'حذف'],
            ],
            'attendance' => [
                'title' => 'الحضور والانصراف (كشك)',
                'actions' => [
                    'view' => 'عرض',
                    'manage' => 'إدارة كاملة',
                    'manual_entry' => 'إدخال يدوي',
                ],
            ],
            'team_attendance' => [
                'title' => 'إدارة حضور الفريق',
                'actions' => [
                    'manage' => 'إدارة الفريق',
                    'check_in' => 'تسجيل وتعديل الدخول',
                    'check_out' => 'تسجيل وتعديل الخروج',
                ],
            ],
            'leaves' => [
                'title' => 'طلبات الإجازات',
                'actions' => ['view' => 'عرض', 'manage' => 'إدارة كاملة', 'approve' => 'اعتماد', 'request' => 'تقديم طلب'],
            ],
            'loans' => [
                'title' => 'السلف والقروض للموظفين',
                'actions' => ['view' => 'عرض', 'manage' => 'إدارة كاملة', 'approve' => 'اعتماد', 'request' => 'تقديم طلب'],
            ],
            'custodies' => [
                'title' => 'العهد العينية (الآلات والمعدات)',
                'actions' => [
                    'view' => 'عرض',
                    'create' => 'إضافة عهدة',
                    'update' => 'تعديل بيانات العهدة',
                    'delete' => 'حذف عهدة',
                    'manage' => 'إدارة حركات العهد (تسليم، إرجاع، نقل، صيانة)',
                ],
            ],
            'custody_categories' => [
                'title' => 'تصنيفات العهد العينية',
                'actions' => [
                    'view' => 'عرض',
                    'manage' => 'إدارة كاملة',
                ],
            ],
            'payroll_inputs' => [
                'title' => 'المكافآت والجزاءات المباشرة',
                'actions' => ['view' => 'عرض', 'manage' => 'إدارة كاملة', 'approve' => 'اعتماد'],
            ],
            'pay_groups' => [
                'title' => 'مجموعات وفئات الدفع',
                'actions' => ['view' => 'عرض', 'manage' => 'إدارة كاملة'],
            ],
            'pay_periods' => [
                'title' => 'فترات الدفع المالية',
                'actions' => ['view' => 'عرض', 'manage' => 'إدارة كاملة'],
            ],
            'overtime_policies' => [
                'title' => 'سياسات العمل الإضافي',
                'actions' => ['view' => 'عرض', 'manage' => 'إدارة كاملة'],
            ],
            'internet_vouchers' => [
                'title' => 'كوبونات الإنترنت والشبكة',
                'actions' => ['view' => 'عرض', 'import' => 'استيراد الأكواد', 'assign' => 'صرف كود لموظف'],
            ],
            'hr_leave_passes' => [
                'title' => 'أذونات الخروج المؤقتة للموظفين',
                'actions' => [
                    'view' => 'عرض',
                    'create' => 'إضافة',
                    'update' => 'تعديل',
                    'delete' => 'حذف',
                    'approve' => 'اعتماد إداري',
                    'gate_check' => 'فحص حراسة البوابة',
                ],
            ],
            'hr_visitors' => [
                'title' => 'إدارة سجلات الزوار',
                'actions' => [
                    'view' => 'عرض',
                    'create' => 'إضافة (تسجيل مسبق)',
                    'update' => 'تعديل',
                    'delete' => 'حذف',
                    'check_in' => 'تسجيل دخول من البوابة',
                    'check_out' => 'تسجيل خروج من البوابة',
                ],
            ],
        ];

        foreach ($permissionsData as $groupKey => $groupData) {
            foreach ($groupData['actions'] as $actionKey => $displayName) {
                if ($groupKey === 'internet_vouchers' || $groupKey === 'hr_leave_passes' || $groupKey === 'hr_visitors') {
                    $permissionName = "{$groupKey}.{$actionKey}";
                } else {
                    $permissionName = "hr.{$groupKey}.{$actionKey}";
                }

                Permission::updateOrCreate(
                    ['name' => $permissionName, 'guard_name' => $guardName],
                    [
                        'module' => $moduleKey,
                        'module_display_name' => $moduleDisplayName,
                        'group_name' => $groupKey,
                        'group_display_name' => $groupData['title'],
                        'action_name' => $actionKey,
                        'display_name' => $displayName,
                    ]
                );
            }
        }
    }
}