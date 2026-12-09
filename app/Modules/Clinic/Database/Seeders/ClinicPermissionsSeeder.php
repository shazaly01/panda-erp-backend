<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class ClinicPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $guardName = 'api';
        $moduleKey = 'clinic';
        $moduleDisplayName = 'العيادات والأرشفة الطبية';

        $permissionsData = [
            'centers' => [
                'title' => 'المراكز الصحية والمستشفيات',
                'actions' => [
                    'view'   => 'عرض المراكز الصحية',
                    'create' => 'إضافة مركز صحي جديد',
                    'update' => 'تعديل بيانات المركز الصحي',
                    'delete' => 'حذف مركز صحي',
                ],
            ],
            'specialties' => [
                'title' => 'التخصصات الطبية',
                'actions' => [
                    'view'   => 'عرض التخصصات الطبية',
                    'create' => 'إضافة تخصص طبي',
                    'update' => 'تعديل تخصص طبي',
                    'delete' => 'حذف تخصص طبي',
                ],
            ],
            'doctors' => [
                'title' => 'الأطباء والكادر الطبي',
                'actions' => [
                    'view'   => 'عرض ملفات الأطباء',
                    'create' => 'إضافة طبيب جديد',
                    'update' => 'تعديل بيانات الطبيب',
                    'delete' => 'حذف ملف طبيب',
                ],
            ],
            'schedules' => [
                'title' => 'جداول ومواعيد عمل الأطباء',
                'actions' => [
                    'view'   => 'عرض جداول الأطباء',
                    'create' => 'إضافة موعد دوام للطبيب',
                    'update' => 'تعديل موعد دوام الطبيب',
                    'delete' => 'حذف موعد دوام الطبيب',
                ],
            ],
            'patients' => [
                'title' => 'الملفات الطبية للمرضى',
                'actions' => [
                    'view'   => 'عرض ملفات المرضى',
                    'create' => 'فتح ملف مريض جديد',
                    'update' => 'تعديل بيانات المريض والتحذيرات الطبية',
                    'delete' => 'حذف ملف مريض',
                ],
            ],
            'shifts' => [
                'title' => 'ورديات العيادات اليومية',
                'actions' => [
                    'view'   => 'عرض ورديات العيادات',
                    'create' => 'إنشاء وردية عيادة',
                    'update' => 'تعديل بيانات الوردية',
                    'open'   => 'فتح وبدء وردية الطبيب',
                    'close'  => 'إغلاق وردية الطبيب',
                ],
            ],
            'visits' => [
                'title' => 'الحجوزات وطابور الزيارات',
                'actions' => [
                    'view'        => 'عرض الحجوزات والطابور',
                    'create'      => 'تسجيل حجز أو زيارة جديدة',
                    'update'      => 'تعديل بيانات الزيارة والتشخيص',
                    'cancel'      => 'إلغاء حجز أو زيارة',
                    'check_in'    => 'تأكيد حضور المريض بالاستقبال',
                    'call_next'   => 'استدعاء المريض التالي للكشف',
                    'send_to_lab' => 'تحويل المريض للمعمل أو الأشعة',
                    'complete'    => 'إنهاء الكشف واعتماد الزيارة',
                ],
            ],
            'medical_records' => [
                'title' => 'الأرشيف الطبي والنتائج',
                'actions' => [
                    'view'     => 'استعراض الأرشيف الطبي للمريض',
                    'create'   => 'رفع وأرشفة مستند أو نتيجة طبية',
                    'verify'   => 'اعتماد المرفقات المرفوعة من المريض',
                    'download' => 'تحميل الملفات الطبية المؤرشفة',
                    'delete'   => 'حذف مستند من الأرشيف الطبي',
                ],
            ],
        ];

        foreach ($permissionsData as $groupKey => $groupData) {
            foreach ($groupData['actions'] as $actionKey => $displayName) {
                $permissionName = "clinic.{$groupKey}.{$actionKey}";

                Permission::updateOrCreate(
                    ['name' => $permissionName, 'guard_name' => $guardName],
                    [
                        'module'              => $moduleKey,
                        'module_display_name' => $moduleDisplayName,
                        'group_name'          => $groupKey,
                        'group_display_name'  => $groupData['title'],
                        'action_name'         => $actionKey,
                        'display_name'        => $displayName,
                    ]
                );
            }
        }
    }
}