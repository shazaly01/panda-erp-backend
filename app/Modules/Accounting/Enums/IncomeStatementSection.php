<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Enums;

/**
 * قسم الحساب في قائمة الدخل متعددة المراحل (Multi-Step Income Statement).
 * يُضبط عادةً على الحسابات الجذرية ويُورث لأبنائه، والحساب بلا قسم يُصنَّف حسب نوعه.
 */
enum IncomeStatementSection: string
{
    case OperatingRevenue = 'operating_revenue'; // الإيرادات التشغيلية
    case CostOfSales = 'cost_of_sales';          // تكلفة المبيعات
    case OperatingExpense = 'operating_expense'; // المصروفات التشغيلية
    case OtherRevenue = 'other_revenue';         // إيرادات وأرباح أخرى
    case OtherExpense = 'other_expense';         // مصروفات وخسائر أخرى

    public function label(): string
    {
        return match ($this) {
            self::OperatingRevenue => 'الإيرادات التشغيلية',
            self::CostOfSales      => 'تكلفة المبيعات',
            self::OperatingExpense => 'المصروفات التشغيلية',
            self::OtherRevenue     => 'إيرادات وأرباح أخرى',
            self::OtherExpense     => 'مصروفات وخسائر أخرى',
        };
    }

    /**
     * هل يزيد القسم الربح (إيراد) أم ينقصه (مصروف)
     */
    public function isRevenue(): bool
    {
        return in_array($this, [self::OperatingRevenue, self::OtherRevenue], true);
    }

    /**
     * نوع الحساب المتوافق مع القسم (لا يُقبل قسم إيراد على حساب مصروف والعكس)
     */
    public function accountType(): AccountType
    {
        return $this->isRevenue() ? AccountType::REVENUE : AccountType::EXPENSE;
    }

    /**
     * القسم الافتراضي لحساب لا يحمل قسماً ولا يرثه: حسب نوعه
     */
    public static function fallbackFor(AccountType $type): ?self
    {
        return match ($type) {
            AccountType::REVENUE => self::OperatingRevenue,
            AccountType::EXPENSE => self::OperatingExpense,
            default              => null,
        };
    }

    /**
     * ترتيب الأقسام في القائمة
     *
     * @return array<int, self>
     */
    public static function ordered(): array
    {
        return [
            self::OperatingRevenue,
            self::CostOfSales,
            self::OperatingExpense,
            self::OtherRevenue,
            self::OtherExpense,
        ];
    }
}
