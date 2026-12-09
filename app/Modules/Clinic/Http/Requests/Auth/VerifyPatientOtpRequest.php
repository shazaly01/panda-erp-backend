<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class VerifyPatientOtpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'phone'       => ['required', 'string', 'max:25'],
            'otp'         => ['required', 'string', 'digits:6'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.required' => 'رقم الهاتف مطلوب.',
            'otp.required'   => 'رمز التحقق مطلوب.',
            'otp.digits'     => 'رمز التحقق يجب أن يتكون من 6 أرقام.',
        ];
    }
}