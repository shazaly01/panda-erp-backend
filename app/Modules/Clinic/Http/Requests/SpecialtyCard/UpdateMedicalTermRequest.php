<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\SpecialtyCard;

use Illuminate\Foundation\Http\FormRequest;

class UpdateMedicalTermRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'     => ['sometimes', 'required', 'string', 'max:150', 'not_regex:/[،,\n]/u'],
            'keywords' => ['nullable', 'string', 'max:255'],
            'has_side' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'  => 'اكتب الخيار.',
            'name.max'       => 'الخيار يجب ألا يتجاوز 150 حرفاً.',
            'name.not_regex' => 'اكتب خياراً واحداً دون فاصلة.',
        ];
    }
}
