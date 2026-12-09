<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\Doctor;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDoctorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'user_id'                      => [
                'required',
                'integer',
                Rule::exists('users', 'id')->whereNull('deleted_at'),
                Rule::unique('clinic_doctors', 'user_id'),
            ],
            'specialty_id'                 => [
                'required',
                'integer',
                Rule::exists('clinic_specialties', 'id')->whereNull('deleted_at'),
            ],
            'license_number'               => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('clinic_doctors', 'license_number'),
            ],
            'title'                        => ['nullable', 'string', 'max:100'],
            'bio'                          => ['nullable', 'string'],
            'default_consultation_minutes' => ['nullable', 'integer', 'min:1', 'max:240'],
            'return_consultation_minutes'  => ['nullable', 'integer', 'min:1', 'max:240'],
            'is_active'                    => ['nullable', 'boolean'],
            'centers'                      => ['nullable', 'array'],
            'centers.*.medical_center_id'  => [
                'required',
                'integer',
                'distinct',
                Rule::exists('clinic_centers', 'id')->whereNull('deleted_at'),
            ],
            'centers.*.room_number'          => ['nullable', 'string', 'max:30'],
            'centers.*.consultation_minutes' => ['nullable', 'integer', 'min:1', 'max:240'],
            'centers.*.max_daily_bookings'   => ['nullable', 'integer', 'min:1', 'max:500'],
            'centers.*.is_active'            => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'user_id.required'                   => 'يجب اختيار حساب المستخدم المرتبط بالطبيب.',
            'user_id.exists'                     => 'حساب المستخدم المحدد غير موجود.',
            'user_id.unique'                     => 'هذا المستخدم مسجل كطبيب مسبقاً.',
            'specialty_id.required'              => 'التخصص الطبي مطلوب.',
            'specialty_id.exists'                => 'التخصص الطبي المحدد غير موجود.',
            'license_number.unique'              => 'رقم الترخيص الطبي مستخدم لطبيب آخر.',
            'centers.*.medical_center_id.exists' => 'أحد المراكز الصحية المحددة غير موجود.',
            'centers.*.medical_center_id.distinct' => 'لا يمكن تكرار نفس المركز الصحي أكثر من مرة.',
        ];
    }
}