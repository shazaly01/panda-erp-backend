<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Support;

use App\Models\User;
use App\Modules\Clinic\Models\Doctor;
use App\Modules\Clinic\Models\MedicalCenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ClinicCenterScope
{
    public static function isUnrestrictedAdmin(User $user): bool
    {
        return $user->hasRole('Super Admin') || $user->hasRole('Clinic Admin');
    }

    public static function hasClinicAccess(User $user, ?Collection $clinicPermissions = null): bool
    {
        if (self::isUnrestrictedAdmin($user)) {
            return true;
        }

        $hasActiveDoctor = Doctor::where('user_id', $user->id)
            ->where('is_active', true)
            ->exists();

        if ($hasActiveDoctor) {
            return true;
        }

        $permissions = $clinicPermissions ?? $user->getAllPermissions()->where('module', 'clinic');

        return $permissions->isNotEmpty();
    }

    /**
     * يُرجع null للمدير غير المقيّد (Super Admin / Clinic Admin)،
     * أو مصفوفة بمعرفات المراكز الصحية النشطة المصرح بها للمستخدم.
     *
     * @return array<int, int>|null
     */
    public static function accessibleCenterIds(User $user): ?array
    {
        if (self::isUnrestrictedAdmin($user)) {
            return null;
        }

        $staffCenterIds = DB::table('clinic_center_staff')
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->pluck('medical_center_id')
            ->map(fn ($id): int => (int) $id);

        $doctor = Doctor::where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        $doctorCenterIds = $doctor
            ? $doctor->medicalCenters()
                ->wherePivot('is_active', true)
                ->pluck('clinic_centers.id')
                ->map(fn ($id): int => (int) $id)
            : collect();

        return $staffCenterIds
            ->merge($doctorCenterIds)
            ->unique()
            ->values()
            ->all();
    }

    public static function accessibleCenters(User $user, array $columns = ['*']): Collection
    {
        $allowedIds = self::accessibleCenterIds($user);

        if ($allowedIds === null) {
            return MedicalCenter::active()
                ->orderBy('name')
                ->get($columns);
        }

        if (empty($allowedIds)) {
            return collect();
        }

        return MedicalCenter::active()
            ->whereIn('id', $allowedIds)
            ->orderBy('name')
            ->get($columns);
    }

    public static function canAccessCenter(User $user, ?int $medicalCenterId, bool $allowNullCenter = false): bool
    {
        if ($medicalCenterId === null) {
            return $allowNullCenter;
        }

        $allowedIds = self::accessibleCenterIds($user);

        if ($allowedIds === null) {
            return true;
        }

        return in_array($medicalCenterId, $allowedIds, true);
    }

    public static function applyCenterFilter(
        Builder $query,
        User $user,
        string $column = 'medical_center_id',
        bool $includeNull = false
    ): Builder {
        $allowedIds = self::accessibleCenterIds($user);

        if ($allowedIds === null) {
            return $query;
        }

        if (empty($allowedIds)) {
            return $includeNull
                ? $query->whereNull($column)
                : $query->whereRaw('1 = 0');
        }

        if ($includeNull) {
            return $query->where(function (Builder $q) use ($column, $allowedIds): void {
                $q->whereIn($column, $allowedIds)
                    ->orWhereNull($column);
            });
        }

        return $query->whereIn($column, $allowedIds);
    }
}