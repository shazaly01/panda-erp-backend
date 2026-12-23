<?php

namespace App\Modules\HR\Database\Seeders;

use App\Modules\HR\Enums\DeductionStage;
use App\Modules\HR\Enums\SalaryRuleCategory;
use App\Modules\HR\Enums\SalaryRuleSystemSource;
use App\Modules\HR\Enums\SalaryRuleType;
use App\Modules\HR\Models\SalaryRule;
use Illuminate\Database\Seeder;

class SalaryRulesSeeder extends Seeder
{
    /**
     * زراعة قواعد الرواتب الافتراضية الجاهزة للعمل مباشرة (مربوطة محاسبياً وبمصادر النظام الآلية)
     * - لا تُعدّل أي قاعدة موجودة مسبقاً حفاظاً على إعدادات المنشأة (إنشاء عند عدم الوجود فقط).
     * - تُربط القاعدة بمصدرها الآلي فقط إذا لم يكن المصدر مربوطاً بقاعدة أخرى وكانت الفئة متوافقة.
     */
    public function run(): void
    {
        $rules = [
            // 1. الراتب الأساسي (قيمته تأتي من العقد)
            [
                'name'                => 'الراتب الأساسي',
                'code'                => 'BASIC',
                'category'            => SalaryRuleCategory::Allowance,
                'type'                => SalaryRuleType::Fixed,
                'account_mapping_key' => 'hr_basic_salary',
                'description'         => 'الراتب الأساسي المتفق عليه في العقد',
            ],
            // 2. بدل السكن (25% من الأساسي)
            [
                'name'                => 'بدل السكن',
                'code'                => 'HOUSING',
                'category'            => SalaryRuleCategory::Allowance,
                'type'                => SalaryRuleType::Formula,
                'formula_expression'  => 'BASIC * 0.25',
                'account_mapping_key' => 'hr_housing_allowance',
                'description'         => '25% من الراتب الأساسي',
            ],
            // 3. بدل النقل (مبلغ ثابت افتراضي يمكن تخصيصه على العقد)
            [
                'name'                => 'بدل النقل',
                'code'                => 'TRANS',
                'category'            => SalaryRuleCategory::Allowance,
                'type'                => SalaryRuleType::Fixed,
                'value'               => 500.00,
                'account_mapping_key' => 'hr_transport_allowance',
                'description'         => 'بدل مواصلات ثابت',
            ],
            // 4. المكافآت والحوافز المتغيرة (تستقبل مدخلات النوع: حافز)
            [
                'name'                => 'المكافآت والحوافز',
                'code'                => 'BONUS',
                'category'            => SalaryRuleCategory::Allowance,
                'type'                => SalaryRuleType::Input,
                'system_source'       => SalaryRuleSystemSource::Bonus,
                'account_mapping_key' => 'hr_other_allowances',
                'description'         => 'تستقبل آلياً الحوافز والمكافآت المتغيرة المسجلة على الموظف',
            ],
            // 5. البدلات المتغيرة (تستقبل مدخلات النوع: بدل)
            [
                'name'                => 'البدلات المتغيرة',
                'code'                => 'VARIABLE_ALLOWANCE',
                'category'            => SalaryRuleCategory::Allowance,
                'type'                => SalaryRuleType::Input,
                'system_source'       => SalaryRuleSystemSource::VariableAllowance,
                'account_mapping_key' => 'hr_other_allowances',
                'description'         => 'تستقبل آلياً البدلات المتغيرة المسجلة على الموظف',
            ],
            // 6. التأمينات الاجتماعية (10% من الأساسي + السكن)
            [
                'name'                => 'التأمينات الاجتماعية',
                'code'                => 'GOSI',
                'category'            => SalaryRuleCategory::Deduction,
                'type'                => SalaryRuleType::Formula,
                'formula_expression'  => '(BASIC + HOUSING) * 0.10',
                'account_mapping_key' => 'hr_gosi_deduction',
                'description'         => 'حصة الموظف في التأمينات',
            ],
            // 7. خصم الإجازات غير المدفوعة بأجر اليوم المعتمد (آلي لأن القرار اتُّخذ مسبقاً باعتماد الإجازة)
            // ملاحظة: لا يوجد خصم آلي للغياب؛ أي خصم مرتبط بالغياب يصدر بقرار تأديبي معتمد بعد التحقيق (لائحة الغياب بدون إذن)
            [
                'name'                => 'خصم الإجازات غير المدفوعة',
                'code'                => 'UNPAID_LEAVE',
                'category'            => SalaryRuleCategory::Deduction,
                'type'                => SalaryRuleType::Formula,
                'formula_expression'  => 'UNPAID_LEAVE_DAYS * DAILY_WAGE',
                'account_mapping_key' => 'hr_basic_salary',
                'description'         => 'أجر أيام الإجازات المعتمدة غير مدفوعة الأجر',
            ],
            // 8. أقساط السلف (تستقبل آلياً الأقساط المستحقة من موديول السلف)
            [
                'name'                => 'السلفيات',
                'code'                => 'LOAN',
                'category'            => SalaryRuleCategory::Deduction,
                'deduction_stage'     => DeductionStage::PostNet,
                'type'                => SalaryRuleType::Input,
                'system_source'       => SalaryRuleSystemSource::LoanInstallment,
                'account_mapping_key' => 'hr_employee_loans',
                'description'         => 'أقساط السلف الشهرية المستحقة',
            ],
            // 9. الجزاءات (تستقبل آلياً الجزاءات التأديبية المعتمدة والجزاءات اليدوية)
            [
                'name'                => 'الجزاءات',
                'code'                => 'PENALTY',
                'category'            => SalaryRuleCategory::Deduction,
                'type'                => SalaryRuleType::Input,
                'system_source'       => SalaryRuleSystemSource::Penalty,
                'account_mapping_key' => 'hr_penalties_income',
                'description'         => 'الجزاءات التأديبية المعتمدة والجزاءات المالية اليدوية',
            ],
            // 10. الاستقطاعات المتغيرة (تستقبل مدخلات النوع: استقطاع)
            [
                'name'                => 'الاستقطاعات المتغيرة',
                'code'                => 'VARIABLE_DEDUCTION',
                'category'            => SalaryRuleCategory::Deduction,
                'deduction_stage'     => DeductionStage::PostNet,
                'type'                => SalaryRuleType::Input,
                'system_source'       => SalaryRuleSystemSource::VariableDeduction,
                'account_mapping_key' => 'hr_other_deductions_payable',
                'description'         => 'تستقبل آلياً الاستقطاعات المتغيرة المسجلة على الموظف',
            ],
            // 11. الجمعية (قيمة متغيرة تُخصص على عقد الموظف)
            [
                'name'                => 'الجمعية',
                'code'                => 'SOCIETY',
                'category'            => SalaryRuleCategory::Deduction,
                'deduction_stage'     => DeductionStage::PostNet,
                'type'                => SalaryRuleType::Input,
                'account_mapping_key' => 'hr_other_deductions_payable',
                'description'         => 'مساهمة الموظف في الجمعية',
            ],
        ];

        foreach ($rules as $definition) {
            // البحث يشمل البنود المؤرشفة لأن قيد تفرّد الكود يشملها؛ البند المؤرشف قرار إداري لا يُعاد إنشاؤه
            $rule = SalaryRule::withTrashed()->firstOrCreate(
                ['code' => $definition['code']],
                [
                    'name'                => $definition['name'],
                    'category'            => $definition['category'],
                    'deduction_stage'     => $definition['deduction_stage'] ?? DeductionStage::PreNet,
                    'type'                => $definition['type'],
                    'value'               => $definition['value'] ?? 0,
                    'formula_expression'  => $definition['formula_expression'] ?? null,
                    'account_mapping_key' => $definition['account_mapping_key'],
                    'description'         => $definition['description'],
                    'is_active'           => true,
                ]
            );

            $this->bindSystemSource($rule, $definition['system_source'] ?? null);
        }
    }

    /**
     * ربط القاعدة بمصدرها الآلي بنفس شروط شاشة القواعد: قاعدة نشطة غير مؤرشفة، من نوع مدخل خارجي،
     * بفئة متوافقة مع المصدر، والمصدر غير مربوط بقاعدة أخرى
     */
    protected function bindSystemSource(SalaryRule $rule, ?SalaryRuleSystemSource $source): void
    {
        if ($source === null || $rule->system_source !== null) {
            return;
        }

        if ($rule->trashed() || ! $rule->is_active || $rule->type !== SalaryRuleType::Input) {
            return;
        }

        if ($rule->category !== $source->requiredCategory()) {
            return;
        }

        $alreadyBound = SalaryRule::withTrashed()
            ->where('system_source', $source->value)
            ->exists();

        if ($alreadyBound) {
            return;
        }

        $rule->update(['system_source' => $source]);
    }
}
