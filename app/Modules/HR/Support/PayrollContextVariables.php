<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

/**
 * المرجع الموحد لمتغيرات النظام المتاحة في معادلات قواعد الرواتب
 * - تُعرَّف جميعها دائماً في السياق الحسابي (بقيمة صفر عند عدم وجود قيمة) حتى لا تفشل المعادلات في الفترات الخالية.
 * - لا يجوز استخدام أي منها ككود لقاعدة راتب، باستثناء القواعد التي يعتمد المحرك على أكوادها صراحةً.
 */
final class PayrollContextVariables
{
    /**
     * أكواد قواعد يقرؤها المحرك بالاسم ويُسمح بتعريفها كقواعد راتب
     */
    public const RULE_OVERRIDABLE = [
        'BASIC',
        'OVERTIME_AMOUNT',
        'OVERTIME_TAX',
    ];

    /**
     * متغيرات النظام (الاسم => الوصف)
     */
    public const VARIABLES = [
        // العقد والأجر
        'BASIC'                      => 'الراتب الأساسي المستحق للفترة (بعد تناسب أيام سريان العقد)',
        'CONTRACT_BASIC'             => 'الراتب الأساسي الكامل في العقد',
        'DAILY_WAGE'                 => 'أجر اليوم (الأساسي ÷ أيام العمل الشهرية في سياسة العمل)',
        'NORMAL_HOUR_RATE'           => 'أجر الساعة العادية',
        'HOLIDAY_HOUR_RATE'          => 'أجر ساعة العطلات الرسمية',
        'REGULAR_OT_HOUR_RATE'       => 'أجر ساعة الإضافي العادي',
        'WAGE_FACTOR'                => 'نسبة وعاء الراتب لاحتساب أجر الساعة',
        'STANDARD_HOURS'             => 'ساعات العمل الشهرية القياسية',
        'WORKING_DAYS'               => 'أيام العمل الشهرية في سياسة العمل',
        'WORKING_HOURS'              => 'ساعات العمل اليومية في سياسة العمل',

        // أيام الفترة والحضور
        'PERIOD_DAYS'                => 'عدد أيام الفترة المالية',
        'EFFECTIVE_DAYS'             => 'أيام سريان العقد داخل الفترة',
        'WORKED_DAYS'                => 'أيام العمل الفعلية (السريان - الغياب - الإجازات غير المدفوعة)',
        'ABSENT_DAYS'                => 'أيام الغياب بدون إذن',
        'UNPAID_LEAVE_DAYS'          => 'أيام الإجازات المعتمدة غير المدفوعة',
        'DELAY_MINUTES'              => 'إجمالي دقائق التأخير',
        'EARLY_LEAVE_MINUTES'        => 'إجمالي دقائق الانصراف المبكر',

        // العمل الإضافي
        'OT_REGULAR_HOURS'           => 'ساعات الإضافي العادي',
        'OT_WEEKEND_HOURS'           => 'ساعات الإضافي في العطلة الأسبوعية',
        'OT_HOLIDAY_HOURS'           => 'ساعات الإضافي في العطلات الرسمية',
        'OT_REGULAR_DAYS'            => 'أيام الإضافي العادي',
        'OT_WEEKEND_DAYS'            => 'أيام الإضافي في العطلة الأسبوعية',
        'OT_HOLIDAY_DAYS'            => 'أيام الإضافي في العطلات الرسمية',
        'OT_REG_HOURS'               => 'ساعات الإضافي العادي (اسم مختصر)',
        'OT_WKD_HOURS'               => 'ساعات الإضافي في العطلة الأسبوعية (اسم مختصر)',
        'OT_HOL_HOURS'               => 'ساعات الإضافي في العطلات الرسمية (اسم مختصر)',
        'OVERTIME_GROSS'             => 'إجمالي استحقاق الإضافي',
        'OVERTIME_AMOUNT'            => 'استحقاق الإضافي',
        'OVERTIME_TAX'               => 'ضريبة الإضافي',
        'NET_OVERTIME'               => 'صافي الإضافي بعد الضريبة',
        'TAX_RATE'                   => 'نسبة ضريبة الإضافي',
        'IS_DAILY_WORKER'            => 'عامل يومية/مؤقت معفى من ضريبة الإضافي (1 أو 0)',

        // المجاميع الحية أثناء الاحتساب
        'GROSS'                      => 'إجمالي الاستحقاقات حتى القاعدة الحالية',
        'TOTAL_ALLOWANCES'           => 'إجمالي الاستحقاقات حتى القاعدة الحالية',
        'PRE_NET_DEDUCTIONS'         => 'إجمالي الاستقطاعات قبل الصافي حتى القاعدة الحالية',
        'NET_BEFORE_POST_DEDUCTIONS' => 'الصافي قبل استقطاعات ما بعد الصافي',
    ];

    /**
     * أسماء المتغيرات المحجوزة التي لا يجوز استخدامها ككود قاعدة راتب
     *
     * @return array<int, string>
     */
    public static function reservedCodes(): array
    {
        return array_values(array_diff(array_keys(self::VARIABLES), self::RULE_OVERRIDABLE));
    }

    /**
     * سياق ابتدائي بكافة متغيرات النظام بقيمة صفر
     *
     * @return array<string, float>
     */
    public static function zeroContext(): array
    {
        return array_fill_keys(array_keys(self::VARIABLES), 0.0);
    }

    public static function isSystemVariable(string $name): bool
    {
        return array_key_exists(strtoupper($name), self::VARIABLES);
    }
}
