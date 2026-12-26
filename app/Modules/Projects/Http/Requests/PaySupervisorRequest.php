<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Requests;

use App\Modules\Accounting\Http\Requests\Concerns\ValidatesPayment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PaySupervisorRequest extends FormRequest
{
    use ValidatesPayment;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'party_type' => ['required', Rule::in(['member', 'employee', 'partner'])],
            'party_id'   => ['required', 'integer'],
            // بدون مبلغ يُصرف كامل المستحق
            'amount'     => ['nullable', 'decimal:0,2', 'min:0.01'],
            ...$this->paymentRules(),
        ];
    }

    public function messages(): array
    {
        return [
            'party_id.required' => 'اختر المشرف.',
            ...$this->paymentMessages(),
        ];
    }
}
