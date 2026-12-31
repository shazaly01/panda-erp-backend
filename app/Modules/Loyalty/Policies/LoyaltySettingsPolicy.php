<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Policies;

use App\Models\User;

/**
 * الإعدادات والمستويات والتقارير والموافقات: صلاحيات على الموديول كله لا على سجل بعينه
 */
class LoyaltySettingsPolicy
{
    public function view(User $user): bool
    {
        return $user->hasPermissionTo('loyalty.settings.view');
    }

    public function update(User $user): bool
    {
        return $user->hasPermissionTo('loyalty.settings.update');
    }

    public function viewReports(User $user): bool
    {
        return $user->hasPermissionTo('loyalty.reports.view');
    }

    public function approveRedemption(User $user): bool
    {
        return $user->hasPermissionTo('loyalty.redemptions.approve');
    }
}
