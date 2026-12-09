<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\Specialty;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSpecialtyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $specialtyId = $this->route('specialty')?->id ?? $this->route('specialty');

        return [
            'code'         => ['sometimes', 'required', 'string', 'max:30', Rule::unique('clinic_specialties', 'code')->ignore($specialtyId)],
            'name'         => ['sometimes', 'required', 'string', 'max:150', Rule::unique('clinic_specialties', 'name')->ignore($specialtyId)],
            'english_name' => ['nullable', 'string', 'max:150'],
            'description'  => ['nullable', 'string'],
            'icon'         => ['nullable', 'string', 'max:100'],
            'sort_order'   => ['nullable', 'integer', 'min:0', 'max:65535'],
            'is_active'    => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required' => 'كود التخصص الطبي مطلوب.',
            'code.unique'   => 'كود التخصص الطبي مستخدم مسبقاً.',
            'name.required' => 'اسم التخصص الطبي مطلوب.',
            'name.unique'   => 'اسم التخصص الطبي مسجل مسبقاً.',
        ];
    }
}