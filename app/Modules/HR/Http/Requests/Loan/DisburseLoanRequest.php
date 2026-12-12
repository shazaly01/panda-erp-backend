<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Loan;

use Illuminate\Foundation\Http\FormRequest;

class DisburseLoanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'box_id' => [
                'nullable',
                'integer',
                'exists:boxes,id',
                'prohibits:bank_account_id,voucher_id',
                'required_without_all:bank_account_id,voucher_id',
            ],
            'bank_account_id' => [
                'nullable',
                'integer',
                'exists:bank_accounts,id',
                'prohibits:box_id,voucher_id',
                'required_without_all:box_id,voucher_id',
            ],
            'payment_date' => ['nullable', 'date'],
            'voucher_id'   => [
                'nullable',
                'integer',
                'exists:vouchers,id',
                'prohibits:box_id,bank_account_id',
                'required_without_all:box_id,bank_account_id',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'box_id.required_without_all'          => 'يجب اختيار خزينة أو حساب بنكي لصرف السلفة، أو تحديد رقم سند صرف قائم.',
            'bank_account_id.required_without_all' => 'يجب اختيار خزينة أو حساب بنكي لصرف السلفة، أو تحديد رقم سند صرف قائم.',
            'voucher_id.required_without_all'      => 'يجب اختيار خزينة أو حساب بنكي لصرف السلفة، أو تحديد رقم سند صرف قائم.',
            'box_id.prohibits'                     => 'يرجى اختيار مصدر صرف واحد فقط (خزينة أو حساب بنكي أو سند صرف قائم).',
            'bank_account_id.prohibits'            => 'يرجى اختيار مصدر صرف واحد فقط (خزينة أو حساب بنكي أو سند صرف قائم).',
            'voucher_id.prohibits'                 => 'يرجى اختيار مصدر صرف واحد فقط (خزينة أو حساب بنكي أو سند صرف قائم).',
            'voucher_id.exists'                    => 'سند الصرف المحدد غير موجود في النظام المحاسبي.',
        ];
    }
}
