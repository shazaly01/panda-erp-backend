<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Requests;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Rules\PostableAccountRule;
use App\Modules\Shareholding\Enums\SurplusLineType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreSurplusPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'               => ['required', 'string', 'max:255'],
            'effective_from'     => ['required', 'date_format:Y-m-d'],
            'decision_ref'       => ['required', 'string', 'max:100'],
            'decision_date'      => ['nullable', 'date_format:Y-m-d'],
            'members_percent'    => ['sometimes', 'decimal:0,2', 'min:0', 'max:100'],
            'notes'              => ['nullable', 'string', 'max:2000'],
            'lines'              => ['present', 'array', 'max:30'],
            'lines.*.name'       => ['required', 'string', 'max:255', 'distinct'],
            'lines.*.type'       => ['required', Rule::in([SurplusLineType::LegalReserve->value, SurplusLineType::Fund->value])],
            'lines.*.percent'    => ['required', 'decimal:0,2', 'gt:0', 'max:100'],
            // بدون حساب يُنشأ حساب للبند تلقائياً
            'lines.*.account_id' => ['nullable', 'required_if:lines.*.type,legal_reserve', 'integer', Rule::exists('accounts', 'id')->withoutTrashed(), new PostableAccountRule()],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'                  => 'اسم السياسة مطلوب.',
            'effective_from.required'        => 'تاريخ سريان السياسة مطلوب.',
            'decision_ref.required'          => 'رقم قرار الجمعية العمومية مطلوب.',
            'lines.*.name.distinct'          => 'اسم البند مكرر.',
            'lines.*.percent.required'       => 'نسبة البند مطلوبة.',
            'lines.*.account_id.required_if' => 'حساب الاحتياطي القانوني مطلوب.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $lines = collect($this->input('lines'));

            if (round((float) $lines->sum('percent'), 2) > 100) {
                $validator->errors()->add('lines', 'مجموع نسب البنود أكبر من 100%.');
            }

            if ($lines->where('type', SurplusLineType::LegalReserve->value)->count() > 1) {
                $validator->errors()->add('lines', 'للاحتياطي القانوني بند واحد فقط.');
            }

            // التوزيع ليس مصروفاً، والحسابات التي تُمسك بأسماء أطراف لا تقبل مبلغاً بلا طرف
            $unsuitable = Account::query()
                ->whereIn('id', $lines->pluck('account_id')->filter())
                ->where(fn ($q) => $q
                    ->whereNotIn('type', [AccountType::LIABILITY->value, AccountType::EQUITY->value])
                    ->orWhereNotNull('subledger_type'))
                ->first();

            if ($unsuitable !== null) {
                $validator->errors()->add('lines', "الحساب ({$unsuitable->code} - {$unsuitable->name}) لا يصلح لبند توزيع. اختر حساب التزامات أو احتياطي.");
            }
        });
    }
}
