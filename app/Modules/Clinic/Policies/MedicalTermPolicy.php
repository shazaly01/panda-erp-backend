<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Policies;

use App\Models\User;
use App\Modules\Clinic\Models\MedicalTerm;

class MedicalTermPolicy
{
    /** الطبيب والاستقبال يضيفان ما ينقص القائمة أثناء العمل، والتعديل والحذف لمن يدير التخصصات. */
    public function create(User $user): bool
    {
        return $user->hasAnyPermission(['clinic.visits.create', 'clinic.visits.update', 'clinic.specialties.update']);
    }

    public function update(User $user, MedicalTerm $term): bool
    {
        return $user->hasPermissionTo('clinic.specialties.update');
    }

    public function delete(User $user, MedicalTerm $term): bool
    {
        return $user->hasPermissionTo('clinic.specialties.update');
    }
}
