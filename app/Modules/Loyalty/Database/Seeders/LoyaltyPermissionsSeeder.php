<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class LoyaltyPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        $permissionsData = [
            'members' => [
                'title' => 'الأعضاء',
                'actions' => [
                    'view'          => 'عرض الأعضاء وحركة نقاطهم',
                    'create'        => 'إضافة عضو (تصلح للكاشير)',
                    'update'        => 'إيقاف عضوية أو تفعيلها',
                    'transfer'      => 'نقل عضو إلى شريحة أخرى',
                    'adjust_points' => 'تسوية نقاط عضو يدوياً',
                ],
            ],
            'segments' => [
                'title' => 'الشرائح',
                'actions' => [
                    'view'   => 'عرض الشرائح',
                    'create' => 'إضافة شريحة',
                    'update' => 'تعديل شريحة',
                    'delete' => 'حذف شريحة بلا أعضاء',
                ],
            ],
            'offers' => [
                'title' => 'العروض',
                'actions' => [
                    'view'   => 'عرض العروض',
                    'create' => 'إضافة عرض',
                    'update' => 'تعديل عرض لم يُستخدم',
                    'stop'   => 'إيقاف عرض',
                    'delete' => 'حذف عرض لم يُستخدم',
                ],
            ],
            'redemptions' => [
                'title' => 'الدفع بالنقاط',
                'actions' => [
                    'approve' => 'الموافقة برمز سري على الدفع بالنقاط',
                ],
            ],
            'settings' => [
                'title' => 'إعدادات النقاط والمستويات',
                'actions' => [
                    'view'   => 'عرض الإعدادات والمستويات',
                    'update' => 'تعديل الإعدادات والمستويات',
                ],
            ],
            'reports' => [
                'title' => 'تقارير الولاء',
                'actions' => [
                    'view' => 'عرض تقارير الولاء',
                ],
            ],
        ];

        foreach ($permissionsData as $groupKey => $groupData) {
            foreach ($groupData['actions'] as $actionKey => $displayName) {
                Permission::updateOrCreate(
                    ['name' => "loyalty.{$groupKey}.{$actionKey}", 'guard_name' => 'api'],
                    [
                        'module'              => 'loyalty',
                        'module_display_name' => 'ولاء العملاء',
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
