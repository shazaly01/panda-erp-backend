<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Requests;

use App\Modules\Accounting\Rules\PeriodIsOpenRule;
use Illuminate\Foundation\Http\FormRequest;

class ApproveDistributionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decision_ref'  => ['required', 'string', 'max:100'],
            'decision_date' => ['required', 'date_format:Y-m-d'],
            'entry_date'    => ['required', 'date_format:Y-m-d', new PeriodIsOpenRule()],
        ];
    }

    public function messages(): array
    {
        return [
            'decision_ref.required'  => 'رقم قرار الجمعية العمومية مطلوب.',
            'decision_date.required' => 'تاريخ القرار مطلوب.',
            'entry_date.required'    => 'تاريخ القيد مطلوب.',
        ];
    }
}
