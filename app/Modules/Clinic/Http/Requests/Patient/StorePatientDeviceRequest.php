<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\Patient;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePatientDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'fcm_token'   => ['required', 'string', 'max:512'],
            'platform'    => ['required', 'string', Rule::in(['android', 'ios'])],
            'app_version' => ['nullable', 'string', 'max:20'],
        ];
    }

    public function messages(): array
    {
        return [
            'fcm_token.required' => 'معرّف الجهاز للإشعارات مطلوب.',
            'platform.required'  => 'نوع الجهاز مطلوب.',
            'platform.in'        => 'نوع الجهاز غير مدعوم.',
        ];
    }
}
