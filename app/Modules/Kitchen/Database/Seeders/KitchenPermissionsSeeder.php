<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class KitchenPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        $permissionsData = [
            'sections' => [
                'title' => 'أقسام المطبخ',
                'actions' => [
                    'view'   => 'عرض الأقسام',
                    'create' => 'إضافة قسم',
                    'update' => 'تعديل قسم وأصنافه',
                    'delete' => 'حذف قسم بلا حركات',
                ],
            ],
            'cooks' => [
                'title' => 'الطباخون',
                'actions' => [
                    'view'   => 'عرض الطباخين',
                    'create' => 'إضافة طباخ',
                    'update' => 'تعديل طباخ ونقله لقسم آخر',
                    'delete' => 'حذف طباخ بلا ورديات',
                ],
            ],
            'shifts' => [
                'title' => 'تسليم العهدة',
                'actions' => [
                    'handover' => 'استلام وتسليم وجرد',
                    'correct'  => 'تصحيح جرد آخر وردية أو طباخها',
                ],
            ],
            'movements' => [
                'title' => 'التالف والضيافة والإرجاع',
                'actions' => [
                    'create' => 'تسجيل تالف أو ضيافة أو إرجاع للمخزن',
                    'delete' => 'حذف تالف أو ضيافة في وردية مفتوحة',
                ],
            ],
            'reports' => [
                'title' => 'تقارير الإنتاج',
                'actions' => [
                    'view' => 'عرض تقارير الإنتاج والكميات المتوقعة',
                ],
            ],
        ];

        foreach ($permissionsData as $groupKey => $groupData) {
            foreach ($groupData['actions'] as $actionKey => $displayName) {
                Permission::updateOrCreate(
                    ['name' => "kitchen.{$groupKey}.{$actionKey}", 'guard_name' => 'api'],
                    [
                        'module'              => 'kitchen',
                        'module_display_name' => 'الإنتاج',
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
