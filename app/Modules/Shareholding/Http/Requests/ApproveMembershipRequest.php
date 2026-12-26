<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Requests;

use App\Modules\Accounting\Rules\PeriodIsOpenRule;
use Illuminate\Foundation\Http\FormRequest;

class ApproveMembershipRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decision_ref'      => ['required', 'string', 'max:100'],
            'decision_date'     => ['required', 'date_format:Y-m-d'],
            'effective_date'    => ['required', 'date_format:Y-m-d', new PeriodIsOpenRule()],
            'settlement_amount' => ['nullable', 'decimal:0,2', 'min:0'],
            'decision_notes'    => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'decision_ref.required'      => 'رقم قرار المجلس مطلوب.',
            'decision_date.required'     => 'تاريخ القرار مطلوب.',
            'settlement_amount.required' => 'المبلغ الذي يُرد للعضو مطلوب (صفر إن لم يُرد شيء).',
        ];
    }

    protected function prepareForValidation(): void
    {
        // يسري القرار من تاريخه ما لم يُحدَّد غيره
        if (! $this->filled('effective_date')) {
            $this->merge(['effective_date' => $this->input('decision_date')]);
        }
    }
}
