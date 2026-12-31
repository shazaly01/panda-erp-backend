<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Policies;

use App\Models\User;
use App\Modules\Loyalty\Models\Offer;

class OfferPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('loyalty.offers.view');
    }

    public function view(User $user, Offer $offer): bool
    {
        return $user->hasPermissionTo('loyalty.offers.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('loyalty.offers.create');
    }

    /** معاينة الأثر قبل الحفظ يحتاجها من يضيف ومن يعدّل */
    public function preview(User $user): bool
    {
        return $user->hasPermissionTo('loyalty.offers.create')
            || $user->hasPermissionTo('loyalty.offers.update');
    }

    public function update(User $user, Offer $offer): bool
    {
        return $user->hasPermissionTo('loyalty.offers.update');
    }

    public function stop(User $user, Offer $offer): bool
    {
        return $user->hasPermissionTo('loyalty.offers.stop');
    }

    public function delete(User $user, Offer $offer): bool
    {
        return $user->hasPermissionTo('loyalty.offers.delete');
    }
}
