<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clinic\Http\Requests\Auth\PatientLoginRequest;
use App\Modules\Clinic\Http\Requests\Auth\PatientRegisterRequest;
use App\Modules\Clinic\Http\Requests\Auth\VerifyPatientOtpRequest;
use App\Modules\Clinic\Http\Resources\PatientAccountResource;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Services\ClinicPatientAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PatientAuthController extends Controller
{
    public function __construct(
        private readonly ClinicPatientAuthService $authService
    ) {}

    public function register(PatientRegisterRequest $request): JsonResponse
    {
        $result = $this->authService->register($request->validated());

        $payload = [
            'message'                => 'تم إنشاء الحساب وإرسال رمز التحقق.',
            'data'                   => new PatientAccountResource($result['account']),
            'otp_expires_in_seconds' => $result['otp_expires_in_seconds'],
        ];

        if ($result['debug_otp'] !== null) {
            $payload['debug_otp'] = $result['debug_otp'];
        }

        return response()->json($payload, 201);
    }

    public function verifyOtp(VerifyPatientOtpRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $result = $this->authService->verifyOtp(
            $validated['phone'],
            $validated['otp'],
            $validated['device_name'] ?? 'patient-mobile'
        );

        return response()->json([
            'message'    => 'تم تفعيل الحساب وتسجيل الدخول بنجاح.',
            'token'      => $result['token'],
            'token_type' => 'Bearer',
            'data'       => new PatientAccountResource($result['account']),
        ]);
    }

    public function resendOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:25'],
        ], [
            'phone.required' => 'رقم الهاتف مطلوب.',
        ]);

        $result = $this->authService->resendOtp($validated['phone']);

        $payload = [
            'message'                => 'تم إعادة إرسال رمز التحقق بنجاح.',
            'otp_expires_in_seconds' => $result['otp_expires_in_seconds'],
        ];

        if ($result['debug_otp'] !== null) {
            $payload['debug_otp'] = $result['debug_otp'];
        }

        return response()->json($payload);
    }

    public function login(PatientLoginRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $result = $this->authService->login(
            $validated['phone'],
            $validated['password'],
            $validated['device_name'] ?? 'patient-mobile'
        );

        return response()->json([
            'message'    => 'تم تسجيل الدخول بنجاح.',
            'token'      => $result['token'],
            'token_type' => 'Bearer',
            'data'       => new PatientAccountResource($result['account']),
        ]);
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
}