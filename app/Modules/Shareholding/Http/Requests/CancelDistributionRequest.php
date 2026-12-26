<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Requests;

use App\Modules\Accounting\Rules\PeriodIsOpenRule;
use Illuminate\Foundation\Http\FormRequest;

class CancelDistributionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:2000'],
            'date'   => ['required', 'date_format:Y-m-d', new PeriodIsOpenRule()],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'سبب الإلغاء مطلوب.',
            'date.required'   => 'تاريخ الإلغاء مطلوب.',
        ];
    }
}
