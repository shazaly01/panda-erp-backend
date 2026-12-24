<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\Auth;

use App\Modules\Clinic\Enums\Gender;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CompletePatientProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'registration_token' => ['required', 'string', 'size:64'],
            'full_name'          => ['required', 'string', 'max:150'],
            'gender'             => ['required', 'string', Rule::enum(Gender::class)],
            'birth_date'         => ['nullable', 'date', 'before_or_equal:today'],
            'device_name'        => ['nullable', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'registration_token.required'             => 'رمز إكمال التسجيل مطلوب.',
            'registration_token.size'                 => 'رمز إكمال التسجيل غير صالح.',
            'full_name.required'                      => 'الاسم الكامل مطلوب.',
            'full_name.max'                           => 'الاسم الكامل يجب ألا يتجاوز 150 حرفاً.',
            'gender.required'                         => 'تحديد الجنس مطلوب.',
            'gender.Illuminate\Validation\Rules\Enum' => 'قيمة الجنس غير صالحة.',
            'birth_date.date'                         => 'صيغة تاريخ الميلاد غير صحيحة.',
            'birth_date.before_or_equal'              => 'تاريخ الميلاد لا يمكن أن يكون في المستقبل.',
        ];
    }
}
