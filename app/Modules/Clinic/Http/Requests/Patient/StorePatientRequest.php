<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\Patient;

use App\Modules\Clinic\Enums\Gender;
use App\Modules\Clinic\Enums\PatientRelationType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePatientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'patient_account_id' => ['nullable', 'integer', Rule::exists('clinic_patient_accounts', 'id')->whereNull('deleted_at')],
            'full_name'          => ['required', 'string', 'max:150'],
            'phone'              => ['nullable', 'string', 'max:25'],
            'gender'             => ['required', 'string', Rule::enum(Gender::class)],
            'birth_date'         => ['nullable', 'date', 'before_or_equal:today'],
            'birth_date_is_approximate' => ['sometimes', 'boolean'],
            'blood_type'         => ['nullable', 'string', Rule::in(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'])],
            'relation_type'      => ['nullable', 'string', Rule::enum(PatientRelationType::class)],
            'medical_alerts'     => ['nullable', 'string'],
            'chronic_diseases'   => ['nullable', 'string'],
            'notes'              => ['nullable', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'patient_account_id.exists' => 'حساب المريض المرتبط غير موجود.',
            'full_name.required'        => 'اسم المريض الكامل مطلوب.',
            'full_name.max'             => 'اسم المريض يجب ألا يتجاوز 150 حرفاً.',
            'gender.required'           => 'تحديد الجنس مطلوب.',
            'gender.Illuminate\Validation\Rules\Enum' => 'قيمة الجنس غير صالحة.',
            'birth_date.date'           => 'صيغة تاريخ الميلاد غير صحيحة.',
            'birth_date.before_or_equal'=> 'تاريخ الميلاد لا يمكن أن يكون في المستقبل.',
            'blood_type.in'             => 'فصيلة الدم المدخلة غير صحيحة.',
            'relation_type.Illuminate\Validation\Rules\Enum' => 'صلة القرابة غير صالحة.',
        ];
    }
}