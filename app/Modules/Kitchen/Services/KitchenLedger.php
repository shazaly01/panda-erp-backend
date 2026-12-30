<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Services;

use App\Modules\Inventory\Models\Product;
use App\Modules\Kitchen\Enums\MovementType;
use App\Modules\Kitchen\Models\KitchenMovement;
use App\Modules\Kitchen\Models\KitchenSection;
use App\Modules\Kitchen\Models\KitchenShift;
use App\Modules\Kitchen\Models\KitchenShiftCount;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * دفتر عهدة القسم: المتوقع = الاستلام + حركات الوردية، والفرق = المجرود - المتوقع.
 * المتوقع يُحسب دائماً من الحركات ولا يُخزَّن، فأي تصحيح لمستند قديم يظهر على صاحبه مباشرة.
 */
class KitchenLedger
{
    public const EPSILON = 0.0000005;

    /**
     * قفل الأقسام بترتيب ثابت: يمنع تسليم العهدة أثناء تسجيل بيع أو صرف عليها
     *
     * @param array<int, int> $sectionIds
     */
    public function lock(array $sectionIds): void
    {
        if ($sectionIds !== []) {
            KitchenSection::withTrashed()->whereIn('id', $sectionIds)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    public function openShift(int $sectionId): ?KitchenShift
    {
        return KitchenShift::query()->where('section_id', $sectionId)->whereNull('closed_at')->latest('id')->first();
    }

    public function lastShift(int $sectionId): ?KitchenShift
    {
        return KitchenShift::query()->where('section_id', $sectionId)->latest('id')->first();
    }

    /**
     * الوردية المسؤولة عن وقت مضى، وإن كان القسم وقتها بلا طباخ فالتي استلمت بعده
     */
    public function shiftAt(int $sectionId, CarbonInterface $time): ?KitchenShift
    {
        return KitchenShift::query()
            ->where('section_id', $sectionId)
            ->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>', $time))
            ->orderBy('id')
            ->first();
    }

    /**
     * @param array<string, mixed> $attributes الأعمدة الإضافية: المستند والصنف المباع والملاحظات
     */
    public function record(
        int $sectionId,
        ?KitchenShift $shift,
        int $productId,
        MovementType $type,
        float $quantity,
        float $unitCost,
        array $attributes = []
    ): KitchenMovement {
        $movement = KitchenMovement::create([
            'happened_at' => Carbon::now(),
            ...$attributes,
            'section_id' => $sectionId,
            'shift_id'   => $shift?->id,
            'product_id' => $productId,
            'type'       => $type,
            'quantity'   => round($quantity, 6),
            'unit_cost'  => round($unitCost, 6),
        ]);

        if ($shift !== null) {
            $this->carryForward($shift, $productId, round($quantity, 6));
        }

        return $movement;
    }

    /**
     * تغيّر المتوقع في وردية مغلقة: إن كانت المادة جُردت عند إغلاقها فالأثر عليها وحدها،
     * وإلا فالوردية التالية استلمت المتوقع دون جرد فيُصحَّح استلامها
     */
    public function carryForward(KitchenShift $shift, int $productId, float $delta): void
    {
        if ($shift->isOpen() || abs($delta) < self::EPSILON) {
            return;
        }

        $counted = KitchenShiftCount::query()->where('shift_id', $shift->id)->where('product_id', $productId)->value('counted_quantity');

        if ($counted === null) {
            $this->pushToNext($shift, $productId, $delta);
        }
    }

    /**
     * نقل تغيّر رصيد الإغلاق إلى استلام الوردية التالية
     */
    public function pushToNext(KitchenShift $shift, int $productId, float $delta): void
    {
        $next = KitchenShift::query()->where('previous_shift_id', $shift->id)->first();

        if ($next === null || abs($delta) < self::EPSILON) {
            return;
        }

        $row = KitchenShiftCount::query()->firstOrNew(['shift_id' => $next->id, 'product_id' => $productId]);

        // استلمها بجرد مستقل: استلامه ثابت، والذي يتغير هو فرق الفترة بينهما
        if ($row->exists && $row->gap_quantity !== null) {
            $row->update(['gap_quantity' => round((float) $row->gap_quantity - $delta, 6)]);

            return;
        }

        if (! $row->exists) {
            $row->is_shared = $next->cook_id !== $shift->cook_id;
        }

        $row->opening_quantity = round((float) $row->opening_quantity + $delta, 6);
        $row->save();

        $this->carryForward($next, $productId, $delta);
    }

    /**
     * سطور المواد لكل وردية
     *
     * @param array<int, int> $shiftIds
     * @return array<int, array<int, array{opening: float, issue: float, sale: float, waste: float, hospitality: float, return: float, expected: float, counted: ?float, closing: float, variance: ?float, gap: ?float, is_shared: bool, unit_cost: float}>>
     */
    public function linesByShift(array $shiftIds): array
    {
        $lines = array_fill_keys($shiftIds, []);

        foreach (array_chunk($shiftIds, 500) as $chunk) {
            foreach (KitchenShiftCount::query()->whereIn('shift_id', $chunk)->get() as $row) {
                $lines[$row->shift_id][$row->product_id] = [
                    ...$this->emptyLine(),
                    'opening'   => (float) $row->opening_quantity,
                    'counted'   => $row->counted_quantity !== null ? (float) $row->counted_quantity : null,
                    'gap'       => $row->gap_quantity !== null ? (float) $row->gap_quantity : null,
                    'is_shared' => $row->is_shared,
                    'unit_cost' => (float) $row->unit_cost,
                ];
            }

            $totals = KitchenMovement::query()
                ->whereIn('shift_id', $chunk)
                ->groupBy('shift_id', 'product_id', 'type')
                ->selectRaw('shift_id, product_id, type, SUM(quantity) as total')
                ->toBase()
                ->get();

            foreach ($totals as $total) {
                $lines[$total->shift_id][$total->product_id] ??= $this->emptyLine();
                $lines[$total->shift_id][$total->product_id][$total->type] = (float) $total->total;
            }
        }

        foreach ($lines as $shiftId => $products) {
            foreach ($products as $productId => $line) {
                $lines[$shiftId][$productId] = $this->withResult($line);
            }
        }

        return $lines;
    }

    /**
     * ما يفترض وجوده في القسم الآن من كل مادة، بالوحدة الأساسية
     *
     * @return array<int, float>
     */
    public function stock(int $sectionId): array
    {
        $last = $this->lastShift($sectionId);
        $stock = $last === null ? [] : array_map(fn (array $line): float => $line['closing'], $this->linesByShift([$last->id])[$last->id]);

        foreach ($this->unattendedTotals($sectionId) as $productId => $quantity) {
            $stock[$productId] = round(($stock[$productId] ?? 0.0) + $quantity, 6);
        }

        return $stock;
    }

    /**
     * مجموع حركات الفترة التي بلا طباخ ولم تُلحق بوردية بعد
     *
     * @return array<int, float>
     */
    public function unattendedTotals(int $sectionId): array
    {
        return KitchenMovement::query()
            ->where('section_id', $sectionId)
            ->whereNull('shift_id')
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity) as total')
            ->toBase()
            ->pluck('total', 'product_id')
            ->map(fn ($total): float => (float) $total)
            ->all();
    }

    /**
     * تكلفة الوحدة الأساسية: آخر تكلفة صُرفت بها المادة للقسم، وإلا تكلفة الصنف المسجلة
     *
     * @param array<int, int> $productIds
     * @return array<int, float>
     */
    public function unitCosts(int $sectionId, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $costs = Product::withTrashed()->whereIn('id', $productIds)->pluck('cost_price', 'id')->map(fn ($cost): float => (float) $cost)->all();

        $lastIssues = KitchenMovement::query()
            ->where('section_id', $sectionId)
            ->where('type', MovementType::Issue->value)
            ->where('quantity', '>', 0)
            ->where('unit_cost', '>', 0)
            ->whereIn('product_id', $productIds)
            ->groupBy('product_id')
            ->selectRaw('MAX(id) as id');

        foreach (KitchenMovement::query()->whereIn('id', $lastIssues)->pluck('unit_cost', 'product_id') as $productId => $cost) {
            $costs[$productId] = (float) $cost;
        }

        return $costs;
    }

    protected function emptyLine(): array
    {
        return [
            'opening' => 0.0, 'issue' => 0.0, 'sale' => 0.0, 'waste' => 0.0, 'hospitality' => 0.0, 'return' => 0.0,
            'expected' => 0.0, 'counted' => null, 'closing' => 0.0, 'variance' => null, 'gap' => null, 'is_shared' => false, 'unit_cost' => 0.0,
        ];
    }

    protected function withResult(array $line): array
    {
        $line['expected'] = round($line['opening'] + $line['issue'] + $line['sale'] + $line['waste'] + $line['hospitality'] + $line['return'], 6);
        $line['closing'] = $line['counted'] ?? $line['expected'];
        $line['variance'] = $line['counted'] !== null ? round($line['counted'] - $line['expected'], 6) : null;

        return $line;
    }
}
