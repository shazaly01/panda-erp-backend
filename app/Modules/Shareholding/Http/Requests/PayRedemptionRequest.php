<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Requests;

use App\Modules\Accounting\Http\Requests\Concerns\ValidatesPayment;
use Illuminate\Foundation\Http\FormRequest;

class PayRedemptionRequest extends FormRequest
{
    use ValidatesPayment;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // بدون مبلغ يُصرف كامل المستحق
            'amount' => ['nullable', 'decimal:0,2', 'min:0.01'],
            ...$this->paymentRules(),
        ];
    }

    public function messages(): array
    {
        return [
            ...$this->paymentMessages(),
        ];
    }
}
