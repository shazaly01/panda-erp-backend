<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services\Subledger;

use App\Modules\Accounting\Models\BankAccount;
use App\Modules\Accounting\Models\Box;
use App\Modules\Core\Models\Partner;
use App\Modules\HR\Models\Employee;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Shareholding\Models\Member;
use Illuminate\Database\Eloquent\Model;

/**
 * السجل المركزي لأنواع الأطراف المساعدة.
 * الصيغة الوحيدة المعتمدة للتخزين هي الاسم الكامل للفئة (FQCN)، والمفتاح المختصر للواجهات فقط.
 */
final class PartyRegistry
{
    /**
     * @var array<string, class-string<Model>>
     */
    private const TYPES = [
        'partner'   => Partner::class,
        'employee'  => Employee::class,
        'box'       => Box::class,
        'bank'      => BankAccount::class,
        'warehouse' => Warehouse::class,
        'member'    => Member::class,
    ];

    /**
     * تحويل المفتاح المختصر أو الاسم الكامل إلى الصيغة المعتمدة، أو null إن كان النوع غير معروف
     */
    public static function normalize(?string $type): ?string
    {
        if ($type === null || $type === '') {
            return null;
        }

        if (isset(self::TYPES[$type])) {
            return self::TYPES[$type];
        }

        return in_array($type, self::TYPES, true) ? $type : null;
    }

    public static function isKnown(?string $type): bool
    {
        return self::normalize($type) !== null;
    }

    /**
     * المفتاح المختصر للنوع (للواجهات والتقارير)
     */
    public static function keyOf(string $type): ?string
    {
        $class = self::normalize($type);
        $key = $class ? array_search($class, self::TYPES, true) : false;

        return $key === false ? null : $key;
    }

    /**
     * جلب سجل الطرف (يشمل المحذوف ناعماً حتى تبقى الكشوف التاريخية قابلة للعرض)
     */
    public static function find(?string $type, int|string|null $id): ?Model
    {
        $class = self::normalize($type);

        if ($class === null || $id === null || $id === '') {
            return null;
        }

        $query = $class::query();

        if (method_exists($class, 'bootSoftDeletes')) {
            $query->withTrashed();
        }

        return $query->find((int) $id);
    }

    /**
     * بيانات العرض الموحدة للطرف: الاسم والكود
     *
     * @return array{name: string, code: string}
     */
    public static function describe(Model $party): array
    {
        return match (true) {
            $party instanceof Partner     => ['name' => (string) $party->name, 'code' => (string) $party->partner_code],
            $party instanceof Employee    => ['name' => (string) $party->full_name, 'code' => (string) ($party->employee_number ?: $party->id)],
            $party instanceof Box         => ['name' => (string) $party->name, 'code' => (string) $party->id],
            $party instanceof BankAccount => ['name' => trim("{$party->bank_name} - {$party->account_name}", ' -'), 'code' => (string) $party->account_number],
            $party instanceof Warehouse   => ['name' => (string) $party->name, 'code' => (string) $party->code],
            $party instanceof Member      => ['name' => (string) $party->name, 'code' => (string) $party->member_number],
            default                       => ['name' => (string) ($party->name ?? $party->getKey()), 'code' => (string) $party->getKey()],
        };
    }
}
