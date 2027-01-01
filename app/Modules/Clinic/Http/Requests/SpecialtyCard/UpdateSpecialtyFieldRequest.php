<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\SpecialtyCard;

use App\Modules\Clinic\Enums\CardFieldFiller;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** نوع السؤال لا يتغير بعد إنشائه، فإجاباته المحفوظة مكتوبة بنوعه. */
class UpdateSpecialtyFieldRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'label'         => ['sometimes', 'required', 'string', 'max:100'],
            'english_label' => ['nullable', 'string', 'max:100'],
            'filled_by'     => ['sometimes', 'required', 'string', Rule::enum(CardFieldFiller::class)],
            'sort_order'    => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ];
    }

    public function messages(): array
    {
        return [
            'label.required' => 'اكتب السؤال.',
            'label.max'      => 'السؤال يجب ألا يتجاوز 100 حرف.',
        ];
    }
}
