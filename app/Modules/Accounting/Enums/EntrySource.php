<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Enums;

enum EntrySource: string
{
    case Manual = 'manual';                 // قيد يدوي من المحاسب
    case Sales = 'sales';                   // قيد آلي من فاتورة مبيعات
    case Purchases = 'purchases';           // قيد آلي من فاتورة مشتريات
    case Inventory = 'inventory';           // قيد آلي من حركة مخزنية (تسوية/تالف)
    case Payroll = 'payroll';               // قيد آلي من مسير الرواتب
    case OpeningBalance = 'opening';        // قيد افتتاحي (رصيد بداية المدة)
    case Payment = 'payment';               // قيد آلي من سند صرف
    case Receipt = 'receipt';               // قيد آلي من سند قبض
    case Shareholding = 'shareholding';     // قيد آلي من المساهمين وتوزيع الأرباح
    case Projects = 'projects';             // قيد آلي من تصفية المشاريع
    case Loyalty = 'loyalty';               // قيد آلي من نقاط ولاء العملاء

    public function label(): string
    {
        return match($this) {
            self::Manual => 'قيد يدوي',
            self::Sales => 'مبيعات',
            self::Purchases => 'مشتريات',
            self::Inventory => 'مخزون',
            self::Payroll => 'رواتب',
            self::OpeningBalance => 'رصيد افتتاحي',
            self::Payment => 'سند صرف',
            self::Receipt => 'سند قبض',
            self::Shareholding => 'المساهمون والأرباح',
            self::Projects => 'المشاريع',
            self::Loyalty => 'ولاء العملاء',
        };
    }
}