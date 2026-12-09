<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\UserResource;
use App\Models\User;
use App\Modules\Clinic\Http\Requests\Auth\ClinicStaffLoginRequest;
use App\Modules\Clinic\Http\Resources\DoctorResource;
use App\Modules\Clinic\Http\Resources\MedicalCenterResource;
use App\Modules\Clinic\Models\Doctor;
use App\Modules\Clinic\Support\ClinicCenterScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class ClinicStaffAuthController extends Controller
{
    public function login(ClinicStaffLoginRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = $this->resolveStaffUser($validated['login']);

        if (! $user || ! Hash::check($validated['password'], (string) $user->password)) {
            return response()->json([
                'message' => 'بيانات الدخول غير صحيحة.',
            ], 401);
        }

        if ($user->status !== 'active') {
            return response()->json([
                'message' => 'حسابك قيد المراجعة حالياً، يرجى تواصلك مع الإدارة لتفعيل الحساب ومنح الصلاحيات.',
            ], 403);
        }

        $user->load(['roles.permissions', 'employee']);

        $doctor = Doctor::with([
            'specialty',
            'medicalCenters' => fn ($query) => $query
                ->where('clinic_centers.is_active', true)
                ->wherePivot('is_active', true),
        ])
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        $clinicPermissions = $user->getAllPermissions()
            ->where('module', 'clinic')
            ->pluck('name')
            ->values();

        if (! ClinicCenterScope::hasClinicAccess($user, $clinicPermissions)) {
            return response()->json([
                'message' => 'ليس لديك صلاحية الوصول إلى نظام العيادات.',
            ], 403);
        }

        $deviceName = trim((string) ($validated['device_name'] ?? 'clinic-staff-device'));
        $token = $user->createToken($deviceName)->plainTextToken;

        return response()->json([
            'message'        => 'تم تسجيل الدخول إلى نظام العيادات بنجاح.',
            'access_token'   => $token,
            'token_type'     => 'Bearer',
            'user'           => new UserResource($user),
            'clinic_context' => $this->buildClinicContext($user, $doctor, $clinicPermissions->all()),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->load(['roles.permissions', 'employee']);

        $doctor = Doctor::with([
            'specialty',
            'medicalCenters' => fn ($query) => $query
                ->where('clinic_centers.is_active', true)
                ->wherePivot('is_active', true),
        ])
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        $clinicPermissions = $user->getAllPermissions()
            ->where('module', 'clinic')
            ->pluck('name')
            ->values()
            ->all();

        return response()->json([
            'user'           => new UserResource($user),
            'clinic_context' => $this->buildClinicContext($user, $doctor, $clinicPermissions),
        ]);
    }

    public function devices(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $currentTokenId = $user->currentAccessToken()?->id;

        $tokens = $user->tokens()
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($token): array => [
                'id'           => $token->id,
                'device_name'  => $token->name,
                'last_used_at' => $token->last_used_at?->toDateTimeString(),
                'created_at'   => $token->created_at?->toDateTimeString(),
                'is_current'   => (int) $token->id === (int) $currentTokenId,
            ]);

        return response()->json([
            'data' => $tokens,
        ]);
    }

    public function revokeDevice(Request $request, int $tokenId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $deleted = $user->tokens()->where('id', $tokenId)->delete();

        if (! $deleted) {
            return response()->json([
                'message' => 'الجلسة أو الجهاز المطلوب غير موجود.',
            ], 404);
        }

        return response()->json([
            'message' => 'تم إنهاء جلسة الجهاز بنجاح.',
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json([
            'message' => 'تم تسجيل الخروج من هذا الجهاز بنجاح.',
        ]);
    }

    protected function resolveStaffUser(string $loginInput): ?User
    {
        $cleaned = str_replace(' ', '', trim($loginInput));
        $fullPhone = preg_match('/^[0-9]{10}$/', $cleaned)
            ? config('app.country_code') . $cleaned
            : null;

        return User::query()
            ->where(function ($query) use ($cleaned, $fullPhone): void {
                if ($fullPhone !== null) {
                    $query->where('phone', $fullPhone)
                        ->orWhere('phone', $cleaned);
                } else {
                    $query->where('phone', $cleaned);
                }

                $query->orWhere('username', $cleaned)
                    ->orWhere('email', $cleaned);
            })
            ->first();
    }

    protected function buildClinicContext(User $user, ?Doctor $doctor, array $clinicPermissions): array
    {
        $staffAssignments = DB::table('clinic_center_staff')
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->get()
            ->values();

        $centers = ClinicCenterScope::accessibleCenters($user);

        return [
            'is_clinic_admin'    => ClinicCenterScope::isUnrestrictedAdmin($user),
            'is_doctor'          => $doctor !== null,
            'doctor'             => $doctor ? new DoctorResource($doctor) : null,
            'staff_assignments'  => $staffAssignments,
            'accessible_centers' => MedicalCenterResource::collection($centers),
            'permissions'        => $clinicPermissions,
        ];
    }
}