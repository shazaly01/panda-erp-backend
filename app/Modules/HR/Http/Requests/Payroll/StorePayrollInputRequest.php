<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Payroll;

use App\Modules\HR\Enums\SalaryRuleSystemSource;
use App\Modules\HR\Models\SalaryRule;
use Illuminate\Foundation\Http\FormRequest;

class StorePayrollInputRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'employee_id'    => ['required', 'exists:employees,id'],
            'salary_rule_id' => [
                'nullable',
                'integer',
                'exists:salary_rules,id',
                function ($attribute, $value, $fail): void {
                    $message = self::ruleCompatibilityError($value, $this->input('type'));
                    if ($message !== null) {
                        $fail($message);
                    }
                },
            ],

            // حصر الأنواع المسموحة فقط لتجنب أي إدخال عشوائي يكسر مسير الرواتب
            'type' => ['required', 'in:bonus,penalty,allowance,deduction'],

            // المبلغ يجب أن يكون رقمياً وأكبر من صفر (حتى الخصم يُكتب كرقم موجب، والنظام يطرحه)
            'amount' => ['required', 'numeric', 'min:0.01'],

            'date' => ['required', 'date'],

            'reason' => ['required', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'type.in' => 'نوع الحركة غير صحيح. الأنواع المسموحة هي: حافز، جزاء، بدل، استقطاع.',
        ];
    }

    /**
     * التحقق من توافق قاعدة الراتب المختارة مع نوع الحركة (الحافز والبدل لقواعد الاستحقاق، والجزاء والاستقطاع لقواعد الاستقطاع)
     */
    public static function ruleCompatibilityError(mixed $ruleId, mixed $type): ?string
    {
        if ($ruleId === null || $ruleId === '' || !is_string($type) || !in_array($type, ['bonus', 'penalty', 'allowance', 'deduction'], true)) {
            return null;
        }

        $rule = SalaryRule::find($ruleId);
        if (!$rule) {
            return null;
        }

        if (!$rule->is_active) {
            return "قاعدة الراتب ({$rule->name}) معطلة ولا يمكن توجيه الحركة إليها.";
        }

        $requiredCategory = SalaryRuleSystemSource::categoryForInputType($type);
        if ($rule->category !== $requiredCategory) {
            return "قاعدة الراتب ({$rule->name}) من فئة ({$rule->category->label()}) ولا تتوافق مع نوع الحركة المختار الذي يتطلب قاعدة من فئة ({$requiredCategory->label()}).";
        }

        return null;
    }
}
