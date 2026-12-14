<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

enum CustodyStatus: string
{
    case Available = 'available';
    case Assigned = 'assigned';
    case InMaintenance = 'in_maintenance';
    case Damaged = 'damaged';
    case Lost = 'lost';
    case Retired = 'retired';
    case ReturnedToWarehouse = 'returned_to_warehouse';

    public function label(): string
    {
        return match ($this) {
            self::Available => 'متاحة',
            self::Assigned => 'بعهدة موظف',
            self::InMaintenance => 'تحت الصيانة',
            self::Damaged => 'تالفة',
            self::Lost => 'مفقودة',
            self::Retired => 'مُكهّنة / مستبعدة',
            self::ReturnedToWarehouse => 'مُرجعة للمخزن',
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
