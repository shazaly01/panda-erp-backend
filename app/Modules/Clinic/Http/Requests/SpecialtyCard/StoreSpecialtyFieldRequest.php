<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\SpecialtyCard;

use App\Modules\Clinic\Enums\CardFieldFiller;
use App\Modules\Clinic\Enums\CardFieldType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSpecialtyFieldRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'label'         => ['required', 'string', 'max:100'],
            'english_label' => ['nullable', 'string', 'max:100'],
            'type'          => ['required', 'string', Rule::enum(CardFieldType::class)],
            'filled_by'     => ['required', 'string', Rule::enum(CardFieldFiller::class)],
            'sort_order'    => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ];
    }

    public function messages(): array
    {
        return [
            'label.required'     => 'اكتب السؤال.',
            'label.max'          => 'السؤال يجب ألا يتجاوز 100 حرف.',
            'type.required'      => 'اختر نوع الإجابة.',
            'filled_by.required' => 'حدد من يملأ السؤال.',
        ];
    }
}
