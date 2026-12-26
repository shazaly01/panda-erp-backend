<?php

declare(strict_types=1);

namespace App\Modules\Projects\Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class ProjectsPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        $permissionsData = [
            'projects' => [
                'title' => 'المشاريع',
                'actions' => [
                    'view'   => 'عرض المشاريع',
                    'create' => 'إضافة مشروع',
                    'update' => 'تعديل مشروع ومشرفيه',
                    'delete' => 'حذف مشروع بلا تسويات',
                ],
            ],
            'settlements' => [
                'title' => 'نصيب المشرفين',
                'actions' => [
                    'view'   => 'عرض نصيب المشرفين',
                    'create' => 'اعتماد نصيب المشرفين',
                    'cancel' => 'إلغاء تسوية معتمدة',
                    'pay'    => 'صرف مستحقات المشرفين',
                ],
            ],
        ];

        foreach ($permissionsData as $groupKey => $groupData) {
            foreach ($groupData['actions'] as $actionKey => $displayName) {
                Permission::updateOrCreate(
                    ['name' => "projects.{$groupKey}.{$actionKey}", 'guard_name' => 'api'],
                    [
                        'module'              => 'projects',
                        'module_display_name' => 'المشاريع',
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
