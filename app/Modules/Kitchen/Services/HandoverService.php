<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Services;

use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Services\RecipeService;
use App\Modules\Kitchen\Models\Cook;
use App\Modules\Kitchen\Models\KitchenMovement;
use App\Modules\Kitchen\Models\KitchenSection;
use App\Modules\Kitchen\Models\KitchenSectionItem;
use App\Modules\Kitchen\Models\KitchenShift;
use App\Modules\Kitchen\Models\KitchenShiftCount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * التسليم والاستلام والجرد عملية واحدة: ما يُجرد هو باقي الأول واستلام الثاني
 */
class HandoverService
{
    public function __construct(
        protected KitchenLedger $ledger,
        protected SectionResolver $resolver,
        protected RecipeService $recipes
    ) {}

    /**
     * cook_id: من يستلم. نفس الطباخ = جرد فقط، وفارغ = إنهاء العمل دون مستلم.
     *
     * @param array{cook_id?: int|null, notes?: string|null, counts?: array<int, array{product_id: int, product_unit_id?: int|null, quantity: float|int|string}>} $data
     * @return array{closed: ?KitchenShift, opened: ?KitchenShift}
     */
    public function handover(KitchenSection $section, array $data, ?int $userId): array
    {
        return DB::transaction(function () use ($section, $data, $userId): array {
            $this->ledger->lock([$section->id]);

            $open = $this->ledger->openShift($section->id);
            $cook = ! empty($data['cook_id']) ? Cook::query()->findOrFail((int) $data['cook_id']) : null;

            if ($open === null && $cook === null) {
                throw ValidationException::withMessages(['cook_id' => ['لا يوجد طباخ مستلم في القسم. اختر من يستلم.']]);
            }

            if ($cook !== null && (! $cook->is_active || ! $section->is_active)) {
                throw ValidationException::withMessages(['cook_id' => ['القسم أو الطباخ موقوف.']]);
            }

            $counts = $this->normalizeCounts($data['counts'] ?? []);
            $now = Carbon::now();

            if ($open !== null) {
                $this->close($open, $section, $counts, $now, $userId, $data['notes'] ?? null);
            }

            $opened = $cook !== null ? $this->open($section, $cook, $open, $counts, $now, $userId) : null;

            return ['closed' => $open, 'opened' => $opened];
        });
    }

    /**
     * تصحيح جرد آخر وردية مغلقة، ومعه استلام من بعدها
     *
     * @param array<int, array{product_id: int, product_unit_id?: int|null, quantity: float|int|string|null}> $counts كمية فارغة = لم تُجرد
     */
    public function correct(KitchenShift $shift, array $counts): KitchenShift
    {
        return DB::transaction(function () use ($shift, $counts): KitchenShift {
            $this->ledger->lock([$shift->section_id]);
            $shift->refresh();

            $isLast = ! KitchenShift::query()->where('section_id', $shift->section_id)->whereNotNull('closed_at')->where('id', '>', $shift->id)->exists();
            if ($shift->isOpen() || ! $isLast) {
                throw ValidationException::withMessages(['shift' => ['يُصحَّح جرد آخر وردية مغلقة فقط، فما قبلها بُني عليه جرد لاحق.']]);
            }

            $lines = $this->ledger->linesByShift([$shift->id])[$shift->id];
            $costs = $this->ledger->unitCosts($shift->section_id, array_column($counts, 'product_id'));
            $next = KitchenShift::query()->where('previous_shift_id', $shift->id)->first();

            foreach ($this->normalizeCounts($counts) as $productId => $quantity) {
                $line = $lines[$productId] ?? null;
                $closing = $quantity ?? ($line['expected'] ?? 0.0);

                KitchenShiftCount::query()->updateOrCreate(
                    ['shift_id' => $shift->id, 'product_id' => $productId],
                    ['counted_quantity' => $quantity, 'unit_cost' => $costs[$productId] ?? 0]
                );

                $this->ledger->pushToNext($shift, $productId, round($closing - ($line['closing'] ?? 0.0), 6));

                if ($next !== null) {
                    KitchenShiftCount::query()
                        ->where('shift_id', $next->id)->where('product_id', $productId)->whereNull('gap_quantity')
                        ->update(['is_shared' => $quantity === null && ($next->cook_id !== $shift->cook_id || ($line['is_shared'] ?? false))]);
                }
            }

            return $shift;
        });
    }

    /**
     * اختيار طباخ خطأ عند الاستلام
     */
    public function changeCook(KitchenShift $shift, Cook $cook): KitchenShift
    {
        return DB::transaction(function () use ($shift, $cook): KitchenShift {
            $this->ledger->lock([$shift->section_id]);
            $shift->refresh();

            if (! $shift->isOpen() || ! $cook->is_active) {
                throw ValidationException::withMessages(['cook_id' => ['يُغيَّر طباخ الوردية المفتوحة فقط، إلى طباخ يعمل.']]);
            }

            $shift->update(['cook_id' => $cook->id]);

            return $shift->load('cook');
        });
    }

    /**
     * المواد المطلوب جردها: المهمة أولاً، ثم مواد وصفات القسم وكل ما له رصيد فيه
     *
     * @return array<int, array{product_id: int, is_required: bool, expected: float}>
     */
    public function countSheet(KitchenSection $section): array
    {
        $important = $section->items()->where('role', KitchenSectionItem::ROLE_COUNT)->pluck('product_id')->all();
        $stock = array_filter($this->ledger->stock($section->id), fn (float $quantity): bool => abs($quantity) >= KitchenLedger::EPSILON);
        $ids = array_values(array_unique([...$important, ...$this->resolver->materialIds($section), ...array_keys($stock)]));

        return array_map(fn (int $productId): array => [
            'product_id'  => $productId,
            'is_required' => in_array($productId, $important, true),
            'expected'    => $stock[$productId] ?? 0.0,
        ], $ids);
    }

    /**
     * @param array<int, float|null> $counts
     */
    protected function close(KitchenShift $shift, KitchenSection $section, array $counts, Carbon $now, ?int $userId, ?string $notes): void
    {
        $lines = $this->ledger->linesByShift([$shift->id])[$shift->id];
        $this->assertCounted($section, $counts, $lines !== []);

        $productIds = array_values(array_unique([...array_keys($lines), ...array_keys($counts)]));
        $costs = $this->ledger->unitCosts($section->id, $productIds);

        foreach ($productIds as $productId) {
            KitchenShiftCount::query()->updateOrCreate(
                ['shift_id' => $shift->id, 'product_id' => $productId],
                ['counted_quantity' => $counts[$productId] ?? null, 'unit_cost' => $costs[$productId] ?? 0]
            );
        }

        $shift->update(['closed_at' => $now, 'closed_by' => $userId, 'notes' => $notes]);
    }

    /**
     * @param array<int, float|null> $counts
     */
    protected function open(KitchenSection $section, Cook $cook, ?KitchenShift $closed, array $counts, Carbon $now, ?int $userId): KitchenShift
    {
        $previous = $closed ?? $this->ledger->lastShift($section->id);
        $previousLines = $previous !== null ? $this->ledger->linesByShift([$previous->id])[$previous->id] : [];
        $unattended = $this->ledger->unattendedTotals($section->id);

        $shift = KitchenShift::create([
            'section_id'        => $section->id,
            'cook_id'           => $cook->id,
            'previous_shift_id' => $previous?->id,
            'opened_at'         => $now,
            'opened_by'         => $userId,
        ]);

        KitchenMovement::query()->where('section_id', $section->id)->whereNull('shift_id')->update(['shift_id' => $shift->id]);

        // جرد مستقل عند الاستلام، وليس باقي طباخ سلّم الآن
        $receivedByCount = $closed === null ? array_filter($counts, fn (?float $quantity): bool => $quantity !== null) : [];

        foreach (array_unique([...array_keys($previousLines), ...array_keys($receivedByCount)]) as $productId) {
            $line = $previousLines[$productId] ?? null;
            $closing = $line['closing'] ?? 0.0;
            $opening = isset($receivedByCount[$productId])
                ? round($receivedByCount[$productId] - ($unattended[$productId] ?? 0.0), 6)
                : $closing;

            if (! isset($receivedByCount[$productId]) && abs($opening) < KitchenLedger::EPSILON) {
                continue;
            }

            KitchenShiftCount::create([
                'shift_id'         => $shift->id,
                'product_id'       => $productId,
                'opening_quantity' => $opening,
                'gap_quantity'     => isset($receivedByCount[$productId]) && $previous !== null ? round($opening - $closing, 6) : null,
                'is_shared'        => ! isset($receivedByCount[$productId]) && $line !== null && $line['counted'] === null
                    && ($line['is_shared'] || $previous->cook_id !== $cook->id),
            ]);
        }

        if ($cook->section_id === null) {
            $cook->update(['section_id' => $section->id]);
        }

        return $shift;
    }

    /**
     * @param array<int, float|null> $counts
     */
    protected function assertCounted(KitchenSection $section, array $counts, bool $hasStock): void
    {
        $counted = array_keys(array_filter($counts, fn (?float $quantity): bool => $quantity !== null));
        $missing = array_diff($section->items()->where('role', KitchenSectionItem::ROLE_COUNT)->pluck('product_id')->all(), $counted);

        if ($missing !== []) {
            $names = Product::withTrashed()->whereIn('id', $missing)->pluck('name')->implode('، ');

            throw ValidationException::withMessages(['counts' => ["أدخل الباقي من المواد المهمة: {$names}. إن لم يبقَ منها شيء اكتب صفراً."]]);
        }

        if ($hasStock && $counted === []) {
            throw ValidationException::withMessages(['counts' => ['أدخل الباقي من مادة واحدة على الأقل.']]);
        }
    }

    /**
     * @return array<int, float|null> بالوحدة الأساسية، وفارغ لما تُرك دون جرد
     */
    protected function normalizeCounts(array $counts): array
    {
        $normalized = [];

        foreach ($counts as $count) {
            $productId = (int) $count['product_id'];
            $normalized[$productId] = isset($count['quantity']) && $count['quantity'] !== ''
                ? $this->recipes->toBaseQuantity($productId, ! empty($count['product_unit_id']) ? (int) $count['product_unit_id'] : null, (float) $count['quantity'])
                : null;
        }

        return $normalized;
    }
}
