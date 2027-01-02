<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreDollarRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'rate'      => ['required', 'decimal:0,4', 'gt:0', 'max:99999999'],
            'rate_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'source'    => ['nullable', 'string', 'max:80'],
        ];
    }

    public function messages(): array
    {
        return [
            'rate.required'             => 'اكتب سعر الدولار.',
            'rate.gt'                   => 'سعر الدولار يجب أن يكون أكبر من صفر.',
            'rate_date.before_or_equal' => 'لا يُسجل سعر بتاريخ قادم.',
        ];
    }
}
