<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveCookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'        => [$this->isMethod('post') ? 'required' : 'sometimes', 'string', 'max:100'],
            'section_id'  => ['nullable', 'integer', Rule::exists('kit_sections', 'id')->withoutTrashed()],
            'employee_id' => [
                'nullable', 'integer', Rule::exists('employees', 'id')->withoutTrashed(),
                Rule::unique('kit_cooks', 'employee_id')->withoutTrashed()->ignore($this->route('cook')),
            ],
            'is_active'   => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'اسم الطباخ', 'section_id' => 'القسم', 'employee_id' => 'الموظف'];
    }

    public function messages(): array
    {
        return ['employee_id.unique' => 'هذا الموظف مضاف طباخاً من قبل.'];
    }
}
