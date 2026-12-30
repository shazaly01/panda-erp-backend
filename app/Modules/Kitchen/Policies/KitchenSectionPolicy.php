<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Policies;

use App\Models\User;
use App\Modules\Kitchen\Models\KitchenSection;
use App\Modules\Purchasing\Models\PurchaseIssue;

class KitchenSectionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('kitchen.sections.view');
    }

    public function view(User $user, KitchenSection $section): bool
    {
        return $user->hasPermissionTo('kitchen.sections.view');
    }

    /**
     * قائمة الأقسام بالاسم فقط: يحتاجها أمين المخزن في إذن الصرف دون صلاحية الموديول، ومن يفلتر التقارير
     */
    public function listOptions(User $user): bool
    {
        return $user->hasPermissionTo('kitchen.sections.view')
            || $user->hasPermissionTo('kitchen.reports.view')
            || $user->can('create', PurchaseIssue::class);
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('kitchen.sections.create');
    }

    public function update(User $user, KitchenSection $section): bool
    {
        return $user->hasPermissionTo('kitchen.sections.update');
    }

    public function delete(User $user, KitchenSection $section): bool
    {
        return $user->hasPermissionTo('kitchen.sections.delete');
    }

    public function viewReports(User $user): bool
    {
        return $user->hasPermissionTo('kitchen.reports.view');
    }
}
