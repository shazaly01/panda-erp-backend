<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Services;

use App\Modules\Clinic\Enums\PatientRelationType;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Core\Services\SequenceService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class ClinicPatientAuthService
{
    private const OTP_TTL_MINUTES = 5;

    public function __construct(
        private readonly SequenceService $sequenceService
    ) {}

    public function register(array $data): array
    {
        $phone = trim((string) $data['phone']);

        $account = DB::transaction(function () use ($data, $phone): PatientAccount {
            $account = PatientAccount::withTrashed()
                ->where('phone', $phone)
                ->first();

            if ($account && $account->trashed()) {
                $account->restore();
            }

            if ($account && $account->phone_verified_at !== null) {
                throw ValidationException::withMessages([
                    'phone' => ['رقم الهاتف مسجل ومفعّل مسبقاً.'],
                ]);
            }

            if (! $account) {
                $account = new PatientAccount();
                $account->phone = $phone;
            }

            $account->full_name = $data['full_name'];
            $account->password = $data['password'];
            $account->phone_verified_at = null;
            $account->status = 'active';
            $account->save();

            $selfProfile = $account->selfProfile()->withTrashed()->first();

            if ($selfProfile && $selfProfile->trashed()) {
                $selfProfile->restore();
            }

            if (! $selfProfile) {
                $fileNumber = $this->sequenceService->generateNumber('clinic_patient_file');

                Patient::create([
                    'patient_account_id' => $account->id,
                    'file_number'        => $fileNumber,
                    'full_name'          => $data['full_name'],
                    'phone'              => $phone,
                    'gender'             => $data['gender'],
                    'birth_date'         => $data['birth_date'] ?? null,
                    'relation_type'      => PatientRelationType::SELF,
                ]);
            } else {
                $selfProfile->update([
                    'full_name'  => $data['full_name'],
                    'phone'      => $phone,
                    'gender'     => $data['gender'],
                    'birth_date' => $data['birth_date'] ?? null,
                ]);
            }

            return $account->load(['selfProfile', 'patients']);
        });

        $otp = $this->issueOtp($phone);

        return [
            'account'                => $account,
            'otp_expires_in_seconds' => self::OTP_TTL_MINUTES * 60,
            'debug_otp'              => app()->isLocal() ? $otp : null,
        ];
    }

    public function verifyOtp(string $phone, string $otp, string $deviceName = 'patient-mobile'): array
    {
        $phone = trim($phone);
        $account = PatientAccount::where('phone', $phone)->first();

        if (! $account) {
            throw ValidationException::withMessages([
                'phone' => ['لا يوجد حساب مرتبط برقم الهاتف المدخل.'],
            ]);
        }

        if (! $account->isActive()) {
            throw ValidationException::withMessages([
                'phone' => ['هذا الحساب موقوف حالياً، يرجى التواصل مع الإدارة.'],
            ]);
        }

        $cachedHash = Cache::get($this->otpCacheKey($phone));

        if (! is_string($cachedHash) || ! Hash::check($otp, $cachedHash)) {
            throw ValidationException::withMessages([
                'otp' => ['رمز التحقق غير صحيح أو منتهي الصلاحية.'],
            ]);
        }

        Cache::forget($this->otpCacheKey($phone));

        $account->update([
            'phone_verified_at' => $account->phone_verified_at ?? now(),
            'last_login_at'     => now(),
        ]);

        $token = $account->createToken($deviceName)->plainTextToken;

        return [
            'account' => $account->fresh(['selfProfile', 'patients']),
            'token'   => $token,
        ];
    }

    public function resendOtp(string $phone): array
    {
        $phone = trim($phone);
        $account = PatientAccount::where('phone', $phone)->first();

        if (! $account) {
            throw ValidationException::withMessages([
                'phone' => ['لا يوجد حساب مرتبط برقم الهاتف المدخل.'],
            ]);
        }

        if (! $account->isActive()) {
            throw ValidationException::withMessages([
                'phone' => ['هذا الحساب موقوف حالياً، يرجى التواصل مع الإدارة.'],
            ]);
        }

        if ($account->phone_verified_at !== null) {
            throw ValidationException::withMessages([
                'phone' => ['رقم الهاتف مفعّل مسبقاً، يمكنك تسجيل الدخول مباشرة.'],
            ]);
        }

        $otp = $this->issueOtp($phone);

        return [
            'otp_expires_in_seconds' => self::OTP_TTL_MINUTES * 60,
            'debug_otp'              => app()->isLocal() ? $otp : null,
        ];
    }

    public function login(string $phone, string $password, string $deviceName = 'patient-mobile'): array
    {
        $phone = trim($phone);
        $account = PatientAccount::where('phone', $phone)->first();

        if (! $account || ! Hash::check($password, (string) $account->password)) {
            throw ValidationException::withMessages([
                'phone' => ['رقم الهاتف أو كلمة المرور غير صحيحة.'],
            ]);
        }

        if (! $account->isActive()) {
            throw ValidationException::withMessages([
                'phone' => ['هذا الحساب موقوف حالياً، يرجى التواصل مع الإدارة.'],
            ]);
        }

        if ($account->phone_verified_at === null) {
            $this->issueOtp($phone);

            throw ValidationException::withMessages([
                'phone' => ['لم يتم تفعيل رقم الهاتف بعد، يرجى إدخال رمز التحقق.'],
            ]);
        }

        $account->update([
            'last_login_at' => now(),
        ]);

        $token = $account->createToken($deviceName)->plainTextToken;

        return [
            'account' => $account->fresh(['selfProfile', 'patients']),
            'token'   => $token,
        ];
    }

    public function logout(PatientAccount $account): void
    {
        $token = $account->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }
    }

    protected function issueOtp(string $phone): string
    {
        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        Cache::put(
            $this->otpCacheKey($phone),
            Hash::make($otp),
            now()->addMinutes(self::OTP_TTL_MINUTES)
        );

        $this->dispatchOtpSms($phone, $otp);

        return $otp;
    }

    protected function dispatchOtpSms(string $phone, string $otp): void
    {
        // =========================================================================
        // TODO [TECH-DEBT: SMS-GATEWAY]
        // بوابة الرسائل القصيرة (BrqSMS) مؤجلة حالياً في المرحلة الأولى.
        // عند تفعيل الخدمة لاحقاً: يتم استبدال السجل أدناه باستدعاء خدمة BrqSMS
        // لإرسال الرسالة: "رمز التحقق الخاص بك في العيادات هو: {$otp}" إلى {$phone}.
        // =========================================================================
        Log::info('[Clinic OTP - SMS Deferred]', [
            'phone' => $phone,
            'otp'   => $otp,
        ]);
    }

    protected function otpCacheKey(string $phone): string
    {
        return 'clinic:patient_otp:' . md5($phone);
    }
}