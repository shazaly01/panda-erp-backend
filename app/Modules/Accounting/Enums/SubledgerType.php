<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Enums;

use App\Modules\Core\Models\Partner;
use App\Modules\HR\Models\Employee;
use App\Modules\Shareholding\Models\Member;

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
    case ShareCapital = 'share_capital';         // رأس مال المساهمين (قيمة الأسهم المدفوعة)
    case ShareRedemption = 'share_redemption';   // قيمة أسهم مستردة مستحقة لمن خرج
    case MemberDividend = 'member_dividend';     // أرباح مستحقة للمساهمين
    case ProjectSupervisor = 'project_supervisor'; // مستحقات مشرفي المشاريع

    public function label(): string
    {
        return match ($this) {
            self::Receivable      => 'ذمم عملاء',
            self::Payable         => 'ذمم موردين',
            self::EmployeeAdvance => 'سلف وعهد موظفين',
            self::ShareCapital    => 'رأس مال المساهمين',
            self::ShareRedemption => 'أسهم مستردة مستحقة',
            self::MemberDividend  => 'أرباح مستحقة للمساهمين',
            self::ProjectSupervisor => 'مستحقات مشرفي المشاريع',
        };
    }

    /**
     * الطبيعة الطبيعية لرصيد الدور: العميل والسلفة مدينان (مستحق للمنشأة)، والمورد دائن (مستحق عليها)
     */
    public function nature(): AccountNature
    {
        return match ($this) {
            self::Receivable, self::EmployeeAdvance => AccountNature::Debit,
            self::Payable, self::ShareCapital, self::ShareRedemption,
            self::MemberDividend, self::ProjectSupervisor => AccountNature::Credit,
        };
    }

    /**
     * فئة الطرف الأساسية على الحساب الرئيسي
     */
    public function partyClass(): string
    {
        return match ($this) {
            self::Receivable, self::Payable => Partner::class,
            self::EmployeeAdvance           => Employee::class,
            self::ShareCapital, self::ShareRedemption,
            self::MemberDividend, self::ProjectSupervisor => Member::class,
        };
    }

    /**
     * كل فئات الأطراف المسموح بها: المشرف قد يكون مساهماً أو موظفاً أو شريكاً، وبقية الأدوار بفئة واحدة
     *
     * @return array<int, class-string>
     */
    public function partyClasses(): array
    {
        return match ($this) {
            self::ProjectSupervisor => [Member::class, Employee::class, Partner::class],
            default                 => [$this->partyClass()],
        };
    }
}
