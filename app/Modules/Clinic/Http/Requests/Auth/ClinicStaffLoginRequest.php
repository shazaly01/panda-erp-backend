<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class ClinicStaffLoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'login'       => ['required', 'string', 'max:150'],
            'password'    => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'login.required'    => 'اسم المستخدم أو البريد الإلكتروني أو رقم الهاتف مطلوب.',
            'password.required' => 'كلمة المرور مطلوبة.',
            'device_name.max'   => 'اسم الجهاز يجب ألا يتجاوز 100 حرف.',
        ];
    }
}