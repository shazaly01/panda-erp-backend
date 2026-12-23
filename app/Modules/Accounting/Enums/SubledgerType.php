<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Enums;

use App\Modules\Core\Models\Partner;
use App\Modules\HR\Models\Employee;

/**
 * دور الحساب الرئيسي (Control Account) في الدفتر المساعد.
 * الحساب الذي يحمل دوراً يُلزم كل سطر قيد عليه بطرف من النوع المسموح به،
 * فيبقى مجموع أرصدة الأطراف مطابقاً لرصيد الحساب في الشجرة دائماً.
 */
enum SubledgerType: string
{
    case Receivable = 'receivable';            // ذمم العملاء
    case Payable = 'payable';                  // ذمم الموردين
    case EmployeeAdvance = 'employee_advance'; // سلف وعهد الموظفين

    public function label(): string
    {
        return match ($this) {
            self::Receivable      => 'ذمم عملاء',
            self::Payable         => 'ذمم موردين',
            self::EmployeeAdvance => 'سلف وعهد موظفين',
        };
    }

    /**
     * الطبيعة الطبيعية لرصيد الدور: العميل والسلفة مدينان (مستحق للمنشأة)، والمورد دائن (مستحق عليها)
     */
    public function nature(): AccountNature
    {
        return match ($this) {
            self::Receivable, self::EmployeeAdvance => AccountNature::Debit,
            self::Payable                           => AccountNature::Credit,
        };
    }

    /**
     * فئة الطرف المسموح بها على الحساب الرئيسي
     */
    public function partyClass(): string
    {
        return match ($this) {
            self::Receivable, self::Payable => Partner::class,
            self::EmployeeAdvance           => Employee::class,
        };
    }
}
