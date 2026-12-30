<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Services;

use App\Modules\Kitchen\Models\KitchenSection;
use App\Modules\Kitchen\Models\KitchenSectionItem;
use App\Modules\Kitchen\Models\KitchenShift;

/**
 * ملخص القسم في اللوحة: أهم المواد الباقية وفرق آخر وردية
 */
class KitchenBoardService
{
    /** عدد المواد في بطاقة القسم */
    protected const CARD_MATERIALS = 5;

    public function __construct(
        protected KitchenLedger $ledger,
        protected MaterialPresenter $materials
    ) {}

    /**
     * @return array{stock: ?list<array<string, mixed>>, stock_count: ?int, last_shift: ?array<string, mixed>}
     */
    public function summary(KitchenSection $section, bool $withStock): array
    {
        if (! $withStock) {
            return ['stock' => null, 'stock_count' => null, 'last_shift' => null];
        }

        $stock = array_filter($this->ledger->stock($section->id), fn (float $quantity): bool => abs($quantity) >= KitchenLedger::EPSILON);
        $important = array_fill_keys($section->items()->where('role', KitchenSectionItem::ROLE_COUNT)->pluck('product_id')->all(), true);
        $costs = $this->ledger->unitCosts($section->id, array_keys($stock));

        // المهمة أولاً ثم الأعلى قيمة
        uksort($stock, fn (int $a, int $b): int => [isset($important[$b]), abs($stock[$b] * ($costs[$b] ?? 0))] <=> [isset($important[$a]), abs($stock[$a] * ($costs[$a] ?? 0))]);

        $shown = array_slice($stock, 0, self::CARD_MATERIALS, true);
        $described = $this->materials->describe(array_keys($shown), $section->id);

        return [
            'stock' => array_map(fn (int $productId): array => [
                'product_id'   => $productId,
                'product_name' => $described[$productId]['name'] ?? null,
                'unit_name'    => $described[$productId]['unit_name'] ?? null,
                'quantity'     => $this->materials->quantity($described[$productId] ?? null, $shown[$productId]),
            ], array_keys($shown)),
            'stock_count' => count($stock),
            'last_shift'  => $this->lastClosedShift($section),
        ];
    }

    protected function lastClosedShift(KitchenSection $section): ?array
    {
        $shift = KitchenShift::query()->with('cook')->where('section_id', $section->id)->whereNotNull('closed_at')->latest('id')->first();

        if ($shift === null) {
            return null;
        }

        $value = 0.0;
        foreach ($this->ledger->linesByShift([$shift->id])[$shift->id] as $line) {
            $value += ($line['variance'] ?? 0.0) * $line['unit_cost'];
        }

        return [
            'id'             => $shift->id,
            'cook_name'      => $shift->cook->name,
            'closed_at'      => $shift->closed_at->toIso8601String(),
            'variance_value' => round($value, 2) + 0.0,
        ];
    }
}
