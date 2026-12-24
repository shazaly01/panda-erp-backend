<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\Auth;

class VerifyPatientOtpRequest extends RequestPatientOtpRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'otp'         => ['required', 'string', 'digits:6'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);
    }

    public function messages(): array
    {
        return array_merge(parent::messages(), [
            'otp.required' => 'رمز التحقق مطلوب.',
            'otp.digits'   => 'رمز التحقق يجب أن يتكون من 6 أرقام.',
        ]);
    }
}
