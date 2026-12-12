<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\SalaryRule;

use App\Modules\Accounting\Models\Account;
use App\Modules\HR\Enums\DeductionStage;
use App\Modules\HR\Enums\SalaryRuleCategory;
use App\Modules\HR\Enums\SalaryRuleType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;

class SalaryRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        // التحقق يتم في الـ Policy المستدعى من المتحكم
        return true;
    }

    /**
     * تنظيف الحقول الدائنة تلقائياً إذا لم تكن الفئة مساهمة شركة، وضبط مرحلة الاستقطاع الافتراضية
     */
    protected function prepareForValidation(): void
    {
        $merged = [];

        if ($this->input('category') !== SalaryRuleCategory::CompanyContribution->value) {
            $merged['credit_account_id'] = null;
            $merged['credit_account_mapping_key'] = null;
        }

        if (!$this->filled('deduction_stage')) {
            $merged['deduction_stage'] = DeductionStage::PreNet->value;
        }

        if ($this->has('account_id') && $this->input('account_id') === '') {
            $merged['account_id'] = null;
        }

        if ($this->has('credit_account_id') && $this->input('credit_account_id') === '') {
            $merged['credit_account_id'] = null;
        }

        if (!empty($merged)) {
            $this->merge($merged);
        }
    }

    public function rules(): array
    {
        $rule = $this->route('salary_rule');
        $ruleId = is_object($rule) ? $rule->id : $rule;
        $companyContributionValue = SalaryRuleCategory::CompanyContribution->value;
        $bracketTypeValue = SalaryRuleType::Bracket->value;

        $transactionalAccountRule = function ($attribute, $value, $fail): void {
            if ($value === null || $value === '') {
                return;
            }
            $account = Account::find($value);
            if ($account && (!$account->is_transactional || !$account->is_active)) {
                $fail('يجب اختيار حساب فرعي نشط يقبل الحركات المالية من شجرة الحسابات.');
            }
        };

        return [
            'name' => ['required', 'string', 'max:255'],

            'code' => [
                'required',
                'string',
                'max:50',
                'unique:salary_rules,code,' . $ruleId,
            ],

            'category'        => ['required', new Enum(SalaryRuleCategory::class)],
            'deduction_stage' => ['nullable', new Enum(DeductionStage::class)],
            'type'            => ['required', new Enum(SalaryRuleType::class)],
            'value'           => ['nullable', 'numeric', 'min:0'],

            'percentage_of_code' => [
                'nullable',
                'string',
                'required_if:type,' . SalaryRuleType::Percentage->value,
            ],

            'formula_expression' => [
                'nullable',
                'string',
                'required_if:type,' . SalaryRuleType::Formula->value,
            ],

            // شرائح متدرجة (تُفحص وتُقبل فقط عندما تكون طريقة الحساب bracket، وتُستثنى تماماً للأنواع الأخرى)
            'brackets'                => ['exclude_unless:type,' . $bracketTypeValue, 'required', 'array', 'min:1'],
            'brackets.*.min_amount'   => ['exclude_unless:type,' . $bracketTypeValue, 'required', 'numeric', 'min:0'],
            'brackets.*.max_amount'   => ['exclude_unless:type,' . $bracketTypeValue, 'nullable', 'numeric', 'gt:brackets.*.min_amount'],
            'brackets.*.rate'         => ['exclude_unless:type,' . $bracketTypeValue, 'required', 'numeric', 'min:0', 'max:100'],
            'brackets.*.fixed_amount' => ['exclude_unless:type,' . $bracketTypeValue, 'nullable', 'numeric', 'min:0'],
            'brackets.*.sequence'     => ['exclude_unless:type,' . $bracketTypeValue, 'nullable', 'integer', 'min:1'],

            // الربط المباشر مع شجرة الحسابات (المعيار الأساسي)
            'account_id' => [
                'nullable',
                'integer',
                'exists:accounts,id',
                $transactionalAccountRule,
                function ($attribute, $value, $fail) use ($companyContributionValue): void {
                    if (
                        $this->input('category') === $companyContributionValue
                        && empty($value)
                        && !$this->filled('account_mapping_key')
                    ) {
                        $fail('يجب تحديد حساب المصروف (المدين) عند اختيار فئة مساهمة شركة.');
                    }
                },
            ],

            'credit_account_id' => [
                'nullable',
                'integer',
                'exists:accounts,id',
                'different:account_id',
                $transactionalAccountRule,
                function ($attribute, $value, $fail) use ($companyContributionValue): void {
                    if (
                        $this->input('category') === $companyContributionValue
                        && empty($value)
                        && !$this->filled('credit_account_mapping_key')
                    ) {
                        $fail('يجب تحديد حساب الالتزام / الهيئة (الدائن) عند اختيار فئة مساهمة شركة.');
                    }
                },
            ],

            // مفاتيح الربط المحاسبي (اختيارية للتوافق مع القواعد القديمة)
            'account_mapping_key' => [
                'nullable',
                'string',
                'exists:account_mappings,key',
            ],

            'credit_account_mapping_key' => [
                'nullable',
                'string',
                'exists:account_mappings,key',
                'different:account_mapping_key',
            ],

            'is_active'   => ['boolean'],
            'description' => ['nullable', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'account_id.exists'                      => 'الحساب المحاسبي المختار غير موجود في شجرة الحسابات.',
            'credit_account_id.exists'               => 'الحساب الدائن المختار غير موجود في شجرة الحسابات.',
            'credit_account_id.different'            => 'لا يمكن أن يكون حساب المصروف (المدين) وحساب الالتزام (الدائن) متطابقين.',
            'credit_account_mapping_key.exists'      => 'مفتاح التوجيه المحاسبي للطرف الدائن غير موجود.',
            'credit_account_mapping_key.different'   => 'لا يمكن أن يكون حساب المصروف (المدين) وحساب الالتزام (الدائن) متطابقين.',
            'brackets.required'                      => 'يجب إدخال شريحة واحدة على الأقل عند اختيار نوع الشرائح المتدرجة.',
            'brackets.min'                           => 'يجب إدخال شريحة واحدة على الأقل عند اختيار نوع الشرائح المتدرجة.',
            'brackets.*.max_amount.gt'               => 'الحد الأقصى للشريحة يجب أن يكون أكبر من الحد الأدنى لها.',
        ];
    }
}