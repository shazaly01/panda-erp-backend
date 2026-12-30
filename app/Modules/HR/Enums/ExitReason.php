<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

enum ExitReason: string
{
    case Resignation = 'resignation';
    case ContractEnd = 'contract_end';
    case Dismissal = 'dismissal';
    case Retirement = 'retirement';
    case Death = 'death';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Resignation => 'استقالة',
            self::ContractEnd => 'انتهاء العقد',
            self::Dismissal   => 'فصل',
            self::Retirement  => 'تقاعد',
            self::Death       => 'وفاة',
            self::Other       => 'سبب آخر',
        };
    }

    public function employeeStatus(): EmployeeStatus
    {
        return $this === self::Dismissal ? EmployeeStatus::Dismissed : EmployeeStatus::EndOfService;
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $case): array => ['id' => $case->value, 'name' => $case->label()], self::cases());
    }
}
