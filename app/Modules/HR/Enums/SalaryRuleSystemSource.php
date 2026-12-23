<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

/**
 * المصادر المالية الآلية التي تُوجَّه مبالغها إلى قاعدة راتب مربوطة صراحةً (قاعدة واحدة لكل مصدر)
 */
enum SalaryRuleSystemSource: string
{
    case LoanInstallment = 'loan_installment';         // أقساط السلف المستحقة
    case Penalty = 'penalty';                          // الجزاءات (التأديبية واليدوية)
    case Bonus = 'bonus';                              // المكافآت والحوافز المتغيرة
    case VariableAllowance = 'variable_allowance';     // البدلات المتغيرة
    case VariableDeduction = 'variable_deduction';     // الاستقطاعات المتغيرة

    public function label(): string
    {
        return match ($this) {
            self::LoanInstallment => 'أقساط السلف',
            self::Penalty => 'الجزاءات',
            self::Bonus => 'المكافآت والحوافز',
            self::VariableAllowance => 'البدلات المتغيرة',
            self::VariableDeduction => 'الاستقطاعات المتغيرة',
        };
    }

    /**
     * فئة قاعدة الراتب الوحيدة المقبولة لاستقبال مبالغ هذا المصدر
     */
    public function requiredCategory(): SalaryRuleCategory
    {
        return match ($this) {
            self::Bonus, self::VariableAllowance => SalaryRuleCategory::Allowance,
            self::LoanInstallment, self::Penalty, self::VariableDeduction => SalaryRuleCategory::Deduction,
        };
    }

    /**
     * المصدر المقابل لنوع المدخل المتغير اليدوي/الآلي في hr_payroll_inputs
     */
    public static function fromInputType(string $type): self
    {
        return match ($type) {
            'bonus' => self::Bonus,
            'allowance' => self::VariableAllowance,
            'penalty' => self::Penalty,
            'deduction' => self::VariableDeduction,
            default => throw new \InvalidArgumentException("نوع المدخل المتغير ({$type}) غير مدعوم."),
        };
    }

    /**
     * فئة قاعدة الراتب المتوافقة مع نوع المدخل المتغير
     */
    public static function categoryForInputType(string $type): SalaryRuleCategory
    {
        return self::fromInputType($type)->requiredCategory();
    }
}
