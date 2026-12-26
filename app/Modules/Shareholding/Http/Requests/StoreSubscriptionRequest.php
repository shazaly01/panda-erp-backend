<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Requests;

use App\Modules\Accounting\Rules\PeriodIsOpenRule;
use App\Modules\Accounting\Http\Requests\Concerns\ValidatesPayment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSubscriptionRequest extends FormRequest
{
    use ValidatesPayment;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'member_id'      => ['required', 'integer', Rule::exists('shr_members', 'id')->withoutTrashed()],
            'date'           => ['required', 'date_format:Y-m-d', new PeriodIsOpenRule()],
            'shares_count'   => ['required', 'integer', 'min:1', 'max:1000000'],
            'notes'          => ['nullable', 'string', 'max:2000'],

            // دفعة أولى اختيارية بنفس تاريخ الاشتراك
            'payment'        => ['nullable', 'array'],
            ...($this->filled('payment') ? [
                'payment.amount' => ['required', 'decimal:0,2', 'min:0.01'],
                ...$this->paymentRules('payment.', withDate: false),
            ] : []),
        ];
    }

    public function messages(): array
    {
        return [
            'member_id.required'    => 'اختر المساهم.',
            'shares_count.required' => 'عدد الأسهم مطلوب.',
            ...$this->paymentMessages('payment.'),
        ];
    }
}
