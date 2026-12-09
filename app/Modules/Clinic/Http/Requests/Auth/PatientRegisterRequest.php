<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\Auth;

use App\Modules\Clinic\Enums\Gender;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PatientRegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'full_name'  => ['required', 'string', 'max:150'],
            'phone'      => ['required', 'string', 'max:25', Rule::unique('clinic_patient_accounts', 'phone')->whereNotNull('phone_verified_at')->whereNull('deleted_at')],
            'password'   => ['required', 'string', 'min:6', 'max:100'],
            'gender'     => ['required', 'string', Rule::enum(Gender::class)],
            'birth_date' => ['nullable', 'date', 'before_or_equal:today'],
        ];
    }

    public function messages(): array
    {
        return [
            'full_name.required'                      => 'الاسم الكامل مطلوب.',
            'full_name.max'                           => 'الاسم الكامل يجب ألا يتجاوز 150 حرفاً.',
            'phone.required'                          => 'رقم الهاتف مطلوب.',
            'phone.unique'                            => 'رقم الهاتف مسجل ومفعّل مسبقاً.',
            'password.required'                       => 'كلمة المرور مطلوبة.',
            'password.min'                            => 'كلمة المرور يجب أن تتكون من 6 أحرف على الأقل.',
            'gender.required'                         => 'تحديد الجنس مطلوب.',
            'gender.Illuminate\Validation\Rules\Enum' => 'قيمة الجنس غير صالحة.',
            'birth_date.date'                         => 'صيغة تاريخ الميلاد غير صحيحة.',
            'birth_date.before_or_equal'              => 'تاريخ الميلاد لا يمكن أن يكون في المستقبل.',
        ];
    }
}