<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

enum CustodyLogAction: string
{
    case Created = 'created';
    case Assigned = 'assigned';
    case Returned = 'returned';
    case ReturnedToWarehouse = 'returned_to_warehouse';
    case Transferred = 'transferred';
    case MaintenanceIn = 'maintenance_in';
    case MaintenanceOut = 'maintenance_out';
    case Damaged = 'damaged';
    case Lost = 'lost';
    case Retired = 'retired';
    case Consumed = 'consumed';
    case QuantityAdded = 'quantity_added';
    case QuantityReduced = 'quantity_reduced';

    public function label(): string
    {
        return match ($this) {
            self::Created => 'إنشاء عهدة',
            self::Assigned => 'تسليم لموظف',
            self::Returned => 'إرجاع من موظف',
            self::ReturnedToWarehouse => 'إرجاع للمخزن',
            self::Transferred => 'نقل بين موظفين',
            self::MaintenanceIn => 'إرسال للصيانة',
            self::MaintenanceOut => 'استلام من الصيانة',
            self::Damaged => 'تسجيل تلف',
            self::Lost => 'تسجيل فقدان',
            self::Retired => 'تكهين / استبعاد',
            self::Consumed => 'استُهلكت عند الموظف',
            self::QuantityAdded => 'زيادة الكمية',
            self::QuantityReduced => 'تصحيح الكمية بالنقص',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
