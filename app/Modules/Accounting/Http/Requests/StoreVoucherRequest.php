<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Rules\PeriodIsOpenRule;
use App\Modules\Accounting\Rules\PostableAccountRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Validator;

class StoreVoucherRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // --- بيانات رأس السند ---
            'branch_id' => ['nullable', 'exists:cost_centers,id'],
            'type' => ['required', new Enum(VoucherType::class)],
            'date' => ['required', 'date', new PeriodIsOpenRule()],
            'paper_ref' => ['nullable', 'string', 'max:255'],
            'bank_ref_number' => ['nullable', 'string', 'max:255'],
            'payee_name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],

            // --- وسيلة الدفع ---
            'box_id' => ['nullable', 'exists:boxes,id'],
            'bank_account_id' => ['nullable', 'exists:bank_accounts,id'],

            // --- العملة والمبلغ ---
            'currency_id' => ['required', 'exists:currencies,id'],
            'exchange_rate' => ['required', 'numeric', 'min:0.0001'],
            'amount' => ['required', 'numeric', 'min:0.01'],

            // --- التفاصيل (السطور) ---
            'details' => ['required', 'array', 'min:1'],
            'details.*.account_id' => ['required', 'exists:accounts,id', new PostableAccountRule()],
            'details.*.cost_center_id' => ['nullable', 'exists:cost_centers,id'],
            'details.*.amount' => ['required', 'numeric', 'min:0.01'],
            'details.*.description' => ['nullable', 'string', 'max:255'],
            'details.*.party_type' => ['nullable', 'string', 'max:255'],
            'details.*.party_id' => ['nullable', 'string', 'max:255'],

            // ربط السطر بالمستند المرجعي (فاتورة مشتريات / مبيعات)
            'details.*.reference_type' => ['nullable', 'string', 'max:255'],
            'details.*.reference_id' => ['nullable', 'integer'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator) {
            $box = $this->input('box_id');
            $bank = $this->input('bank_account_id');

            if (!$box && !$bank) {
                $validator->errors()->add('payment_method', 'يجب تحديد وسيلة الدفع (خزينة أو حساب بنكي).');
            }

            if ($box && $bank) {
                $validator->errors()->add('payment_method', 'لا يمكن اختيار خزينة وحساب بنكي في نفس الوقت.');
            }

            $totalAmount = (float) $this->input('amount');
            $detailsSum = collect($this->input('details'))->sum('amount');

            if (abs($totalAmount - $detailsSum) > 0.001) {
                $validator->errors()->add('amount', "مجموع مبالغ التفاصيل ({$detailsSum}) لا يساوي إجمالي السند ({$totalAmount}).");
            }
        });
    }

    public function attributes(): array
    {
        return [
            'branch_id' => 'الفرع',
            'date' => 'تاريخ السند',
            'paper_ref' => 'الرقم المرجعي الورقي',
            'bank_ref_number' => 'رقم الشيك / العملية',
            'box_id' => 'الخزينة',
            'bank_account_id' => 'الحساب البنكي',
            'payee_name' => 'اسم المستفيد / الدافع',
            'details' => 'تفاصيل السند',
            'details.*.account_id' => 'الحساب في السطر',
            'details.*.party_type' => 'نوع الطرف المستفيد',
            'details.*.party_id' => 'رقم الطرف المستفيد',
            'details.*.reference_type' => 'نوع المستند المرجعي',
            'details.*.reference_id' => 'رقم المستند المرجعي',
        ];
    }
}