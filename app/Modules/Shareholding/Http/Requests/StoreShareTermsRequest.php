<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreShareTermsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'effective_from'        => ['required', 'date_format:Y-m-d'],
            'share_value'           => ['required', 'decimal:0,2', 'min:0.01'],
            'entry_fee'             => ['sometimes', 'decimal:0,2', 'min:0'],
            'max_ownership_percent' => ['nullable', 'decimal:0,2', 'gt:0', 'max:100'],
            'decision_ref'          => ['required', 'string', 'max:100'],
            'decision_date'         => ['nullable', 'date_format:Y-m-d'],
            'notes'                 => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'effective_from.required' => 'تاريخ سريان القرار مطلوب.',
            'share_value.required'    => 'قيمة السهم مطلوبة.',
            'decision_ref.required'   => 'رقم قرار الجمعية العمومية مطلوب.',
        ];
    }
}
