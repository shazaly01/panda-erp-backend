<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clinic\Http\Requests\Patient\StorePatientDeviceRequest;
use App\Modules\Clinic\Models\PatientDevice;
use Illuminate\Http\JsonResponse;

class PatientDeviceController extends Controller
{
    /** تسجيل الجهاز لاستقبال الإشعارات؛ الجهاز يتبع آخر حساب دخل منه. */
    public function store(StorePatientDeviceRequest $request): JsonResponse
    {
        $account = $request->user();

        PatientDevice::updateOrCreate(
            ['fcm_token' => $request->validated('fcm_token')],
            [
                'patient_account_id' => $account->id,
                'access_token_id'    => $account->currentAccessToken()?->id,
                'platform'           => $request->validated('platform'),
                'app_version'        => $request->validated('app_version'),
                'last_seen_at'       => now(),
            ]
        );

        return response()->json(['message' => 'تم تسجيل الجهاز لاستقبال الإشعارات.']);
    }
}
