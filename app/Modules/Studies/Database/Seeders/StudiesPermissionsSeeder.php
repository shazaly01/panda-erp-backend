<?php

declare(strict_types=1);

namespace App\Modules\Studies\Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class StudiesPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        $permissionsData = [
            'prices' => [
                'title' => 'الأسعار',
                'actions' => [
                    'view'   => 'عرض البنود والأسعار والولايات',
                    'manage' => 'تسجيل الأسعار وسعر الدولار وتعديل البنود والولايات',
                ],
            ],
            'studies' => [
                'title' => 'الدراسات',
                'actions' => [
                    'view'    => 'عرض الدراسات',
                    'create'  => 'إضافة دراسة',
                    'update'  => 'تعديل دراسة',
                    'publish' => 'نشر دراسة أو إخفاؤها',
                    'delete'  => 'حذف دراسة',
                    'start'   => 'بدء مشروع من دراسة',
                ],
            ],
            'requests' => [
                'title' => 'طلبات البدء والعمولات',
                'actions' => [
                    'view'   => 'عرض الطلبات والعمولات',
                    'manage' => 'متابعة الطلبات وعمولات الموردين',
                ],
            ],
            'app' => [
                'title' => 'التطبيق',
                'actions' => [
                    'notify'   => 'إرسال إشعار لمستخدمي التطبيق',
                    'settings' => 'إعدادات الدراسات والتطبيق',
                ],
            ],
        ];

        foreach ($permissionsData as $groupKey => $groupData) {
            foreach ($groupData['actions'] as $actionKey => $displayName) {
                Permission::updateOrCreate(
                    ['name' => "studies.{$groupKey}.{$actionKey}", 'guard_name' => 'api'],
                    [
                        'module'              => 'studies',
                        'module_display_name' => 'دراسات الجدوى',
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
