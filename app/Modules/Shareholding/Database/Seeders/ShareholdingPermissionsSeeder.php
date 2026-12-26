<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class ShareholdingPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        $permissionsData = [
            'members' => [
                'title' => 'المساهمون',
                'actions' => [
                    'view'   => 'عرض المساهمين وشهاداتهم',
                    'create' => 'إضافة مساهم',
                    'update' => 'تعديل بيانات مساهم',
                    'delete' => 'حذف مساهم بلا أسهم',
                    'import' => 'إدخال الأسهم الافتتاحية',
                ],
            ],
            'share_terms' => [
                'title' => 'قيمة السهم ورسوم الدخول',
                'actions' => [
                    'view'   => 'عرض قرارات قيمة السهم',
                    'create' => 'تسجيل قرار قيمة السهم',
                    'delete' => 'حذف قرار لم يُستخدم',
                ],
            ],
            'subscriptions' => [
                'title' => 'شراء الأسهم وسدادها',
                'actions' => [
                    'view'   => 'عرض الاشتراكات',
                    'create' => 'تسجيل شراء أسهم',
                    'pay'    => 'قبض سداد الأسهم',
                    'cancel' => 'إلغاء اشتراك لم يُسدد',
                ],
            ],
            'requests' => [
                'title' => 'التنازل وإنهاء العضوية',
                'actions' => [
                    'view'   => 'عرض الطلبات',
                    'create' => 'تسجيل طلب أو إلغاؤه',
                    'decide' => 'تسجيل قرار المجلس في الطلب',
                    'pay'    => 'صرف قيمة أسهم من خرج',
                ],
            ],
            'policies' => [
                'title' => 'سياسة توزيع الفائض',
                'actions' => [
                    'view'   => 'عرض سياسات التوزيع',
                    'create' => 'تسجيل قرار توزيع',
                    'delete' => 'حذف سياسة لم تُستخدم',
                ],
            ],
            'distributions' => [
                'title' => 'توزيع الأرباح',
                'actions' => [
                    'view'    => 'عرض التوزيعات',
                    'create'  => 'احتساب توزيع وحفظه كمسودة',
                    'approve' => 'اعتماد التوزيع وإثبات قيده',
                    'cancel'  => 'إلغاء توزيع معتمد',
                    'pay'     => 'صرف الأرباح للمساهمين',
                ],
            ],
            'reports' => [
                'title' => 'تقارير المساهمين',
                'actions' => [
                    'view' => 'عرض ملخص ومطابقة الأسهم',
                ],
            ],
        ];

        foreach ($permissionsData as $groupKey => $groupData) {
            foreach ($groupData['actions'] as $actionKey => $displayName) {
                Permission::updateOrCreate(
                    ['name' => "shareholding.{$groupKey}.{$actionKey}", 'guard_name' => 'api'],
                    [
                        'module'              => 'shareholding',
                        'module_display_name' => 'المساهمون وتوزيع الأرباح',
                        'group_name'          => $groupKey,
                        'group_display_name'  => $groupData['title'],
                        'action_name'         => $actionKey,
                        'display_name'        => $displayName,
                    ]
                );
            }
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
}
