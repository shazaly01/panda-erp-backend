<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Services;

use App\Modules\Clinic\Enums\PatientRelationType;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\PatientDevice;
use App\Modules\Core\Services\SequenceService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * دخول المرضى برقم الهاتف ورمز التحقق فقط (بدون كلمة مرور).
 */
class ClinicPatientAuthService
{
    public function __construct(
        private readonly SequenceService $sequenceService,
        private readonly PatientOtpService $otpService,
        private readonly PatientLinkService $linkService
    ) {}

    public function requestOtp(string $phone): array
    {
        return $this->otpService->issue($phone);
    }

    /**
     * يدخل صاحب الحساب مباشرة، ويعطي الرقم الجديد رمزاً مؤقتاً لإكمال بياناته.
     *
     * @return array{account: PatientAccount|null, token: string|null, registration_token: string|null}
     */
    public function verifyOtp(string $phone, string $otp, string $deviceName): array
    {
        $this->otpService->verify($phone, $otp);

        $account = PatientAccount::withTrashed()->where('phone', $phone)->first();

        if (! $account) {
            $registrationToken = Str::random(64);
            Cache::put(
                $this->registrationKey($registrationToken),
                $phone,
                now()->addMinutes((int) config('clinic.patient_app.registration_ttl_minutes'))
            );

            return ['account' => null, 'token' => null, 'registration_token' => $registrationToken];
        }

        if ($account->trashed() || ! $account->isActive()) {
            throw ValidationException::withMessages([
                'phone' => ['هذا الحساب موقوف حالياً، يرجى التواصل مع الإدارة.'],
            ]);
        }

        return $this->openSession($account, $deviceName);
    }

    /**
     * @return array{account: PatientAccount, token: string, registration_token: null}
     */
    public function completeProfile(array $data, string $deviceName): array
    {
        $registrationKey = $this->registrationKey((string) $data['registration_token']);
        $phone = Cache::get($registrationKey);

        if (! is_string($phone)) {
            throw ValidationException::withMessages([
                'registration_token' => ['انتهت مهلة إكمال التسجيل، يرجى طلب رمز تحقق جديد.'],
            ]);
        }

        $account = DB::transaction(function () use ($data, $phone): PatientAccount {
            if (PatientAccount::withTrashed()->where('phone', $phone)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages([
                    'phone' => ['رقم الهاتف مسجل مسبقاً، يرجى تسجيل الدخول.'],
                ]);
            }

            $account = PatientAccount::create([
                'full_name' => $data['full_name'],
                'phone'     => $phone,
                // الدخول بالرمز فقط: قيمة عشوائية لا يعرفها أحد لأن العمود إلزامي
                'password'  => Str::random(64),
                'status'    => 'active',
            ]);

            Patient::create([
                'patient_account_id' => $account->id,
                'file_number'        => $this->sequenceService->generateNumber('clinic_patient_file'),
                'full_name'          => $data['full_name'],
                'phone'              => $phone,
                'gender'             => $data['gender'],
                'birth_date'         => $data['birth_date'] ?? null,
                'relation_type'      => PatientRelationType::SELF,
            ]);

            $this->linkService->requestForMatchingFiles($account);

            return $account;
        });

        Cache::forget($registrationKey);

        return $this->openSession($account, $deviceName);
    }

    public function logout(PatientAccount $account): void
    {
        $token = $account->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            PatientDevice::where('access_token_id', $token->id)->delete();
            $token->delete();
        }
    }

    private function openSession(PatientAccount $account, string $deviceName): array
    {
        $account->update([
            'phone_verified_at' => $account->phone_verified_at ?? now(),
            'last_login_at'     => now(),
        ]);

        return [
            'account'            => $account->fresh(['selfProfile', 'patients']),
            'token'              => $account->createToken($deviceName)->plainTextToken,
            'registration_token' => null,
        ];
    }

    private function registrationKey(string $token): string
    {
        return 'clinic:patient_registration:' . hash('sha256', $token);
    }
}
