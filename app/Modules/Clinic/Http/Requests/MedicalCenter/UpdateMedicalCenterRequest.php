<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\MedicalCenter;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMedicalCenterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $centerId = $this->route('medical_center')?->id ?? $this->route('medical_center');

        return [
            'code'         => ['sometimes', 'required', 'string', 'max:30', Rule::unique('clinic_centers', 'code')->ignore($centerId)],
            'name'         => ['sometimes', 'required', 'string', 'max:150'],
            'english_name' => ['nullable', 'string', 'max:150'],
            'type'         => ['nullable', 'string', Rule::in(['clinic', 'medical_center', 'hospital', 'polyclinic'])],
            'phone'        => ['nullable', 'string', 'max:25'],
            'email'        => ['nullable', 'email', 'max:150'],
            'city'         => ['nullable', 'string', 'max:100'],
            'address'      => ['nullable', 'string', 'max:255'],
            'latitude'     => ['nullable', 'numeric', 'between:-90,90'],
            'longitude'    => ['nullable', 'numeric', 'between:-180,180'],
            'is_active'    => ['nullable', 'boolean'],
            'notes'        => ['nullable', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required'     => 'كود المركز الصحي مطلوب.',
            'code.unique'       => 'كود المركز الصحي مستخدم مسبقاً.',
            'code.max'          => 'كود المركز الصحي يجب ألا يتجاوز 30 حرفاً.',
            'name.required'     => 'اسم المركز الصحي مطلوب.',
            'name.max'          => 'اسم المركز الصحي يجب ألا يتجاوز 150 حرفاً.',
            'type.in'           => 'نوع المنشأة الطبية غير صالح.',
            'email.email'       => 'صيغة البريد الإلكتروني غير صحيحة.',
            'latitude.between'  => 'خط العرض يجب أن يكون بين -90 و 90.',
            'longitude.between' => 'خط الطول يجب أن يكون بين -180 و 180.',
        ];
    }
}