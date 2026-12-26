<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CalculateDistributionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'fiscal_year_id'  => ['required', 'integer', Rule::exists('fiscal_years', 'id')->withoutTrashed()],
            // عجز سابق لاستخدام النظام، لأول توزيع فقط
            'opening_deficit' => ['nullable', 'decimal:0,2', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'fiscal_year_id.required' => 'اختر السنة المالية.',
        ];
    }
}
