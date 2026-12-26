<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clinic\Http\Requests\Auth\CompletePatientProfileRequest;
use App\Modules\Clinic\Http\Requests\Auth\RequestPatientOtpRequest;
use App\Modules\Clinic\Http\Requests\Auth\VerifyPatientOtpRequest;
use App\Modules\Clinic\Http\Resources\PatientAccountResource;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Services\ClinicPatientAuthService;
use App\Modules\Clinic\Services\PatientAccountDeletionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PatientAuthController extends Controller
{
    private const DEFAULT_DEVICE = 'patient-mobile';

    public function __construct(
        private readonly ClinicPatientAuthService $authService
    ) {}

    public function requestOtp(RequestPatientOtpRequest $request): JsonResponse
    {
        $result = $this->authService->requestOtp($request->validated('phone'));

        $payload = [
            'message'                => 'تم إرسال رمز التحقق إلى هاتفك.',
            'otp_expires_in_seconds' => $result['expires_in_seconds'],
            'resend_after_seconds'   => $result['resend_after_seconds'],
        ];

        if ($result['debug_code'] !== null) {
            $payload['debug_otp'] = $result['debug_code'];
        }

        return response()->json($payload);
    }

    public function verifyOtp(VerifyPatientOtpRequest $request): JsonResponse
    {
        $result = $this->authService->verifyOtp(
            $request->validated('phone'),
            $request->validated('otp'),
            $request->validated('device_name') ?? self::DEFAULT_DEVICE
        );

        if ($result['account'] === null) {
            return response()->json([
                'message'               => 'تم التحقق من الرقم، يرجى إكمال بياناتك.',
                'registration_required' => true,
                'registration_token'    => $result['registration_token'],
            ]);
        }

        return $this->sessionResponse($result, 'تم تسجيل الدخول بنجاح.');
    }

    public function completeProfile(CompletePatientProfileRequest $request): JsonResponse
    {
        $result = $this->authService->completeProfile(
            $request->validated(),
            $request->validated('device_name') ?? self::DEFAULT_DEVICE
        );

        return $this->sessionResponse($result, 'تم إنشاء حسابك بنجاح.', 201);
    }

    public function me(Request $request): PatientAccountResource
    {
        /** @var PatientAccount $account */
        $account = $request->user();
        $account->load(['selfProfile', 'patients']);

        return new PatientAccountResource($account);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var PatientAccount $account */
        $account = $request->user();
        $this->authService->logout($account);

        return response()->json([
            'message' => 'تم تسجيل الخروج بنجاح.',
        ]);
    }

    public function destroy(Request $request, PatientAccountDeletionService $deletionService): JsonResponse
    {
        /** @var PatientAccount $account */
        $account = $request->user();

        // حتى لا يتجاوز الموقوف إيقافه بحذف الحساب ثم التسجيل من جديد
        abort_unless($account->isActive(), 403, 'هذا الحساب موقوف حالياً، يرجى التواصل مع الإدارة.');

        $deletionService->delete($account);

        return response()->json([
            'message' => 'تم حذف حسابك نهائياً.',
        ]);
    }

    private function sessionResponse(array $result, string $message, int $status = 200): JsonResponse
    {
        return response()->json([
            'message'               => $message,
            'registration_required' => false,
            'token'                 => $result['token'],
            'token_type'            => 'Bearer',
            'data'                  => new PatientAccountResource($result['account']),
        ], $status);
    }
}
