<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Services;

use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Services\RecipeService;
use App\Modules\Kitchen\Enums\MovementType;
use App\Modules\Kitchen\Models\KitchenMovement;
use App\Modules\Kitchen\Models\KitchenSection;
use App\Modules\Kitchen\Models\KitchenShift;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesInvoiceItem;
use App\Modules\Sales\Models\SalesReturn;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * خصم وصفات الأصناف المباعة من عهدة القسم الذي يحضّرها، دون أي أثر محاسبي أو مخزني.
 * المطابقة بالفرق: يُسجَّل ما زاد على الفاتورة ويُعكس ما نقص على الطباخ الذي سُجِّل عليه أصلاً.
 */
class SalesConsumptionService
{
    public function __construct(
        protected KitchenLedger $ledger,
        protected SectionResolver $resolver,
        protected RecipeService $recipes
    ) {}

    /**
     * @param CarbonInterface|null $originallyPostedAt وقت الترحيل الأول عند تعديل فاتورة مرحّلة، فتُحسب الزيادة على طباخ ذلك الوقت
     */
    public function sync(SalesInvoice $invoice, ?int $userId, ?CarbonInterface $originallyPostedAt = null): void
    {
        if (! config('kitchen.enabled')) {
            return;
        }

        $recorded = $this->recorded($invoice);
        $items = $invoice->items()->with('product')->get();
        $sections = $this->assignSections($invoice, $items, $recorded, $originallyPostedAt);

        $desired = [];
        foreach ($items as $item) {
            $sectionId = $sections[(int) $item->product_id] ?? null;
            if ($sectionId !== null) {
                $desired[$sectionId][(int) $item->product_id] = ($desired[$sectionId][(int) $item->product_id] ?? 0.0)
                    + $this->recipes->toBaseQuantity((int) $item->product_id, $item->unit_id ? (int) $item->unit_id : null, (float) $item->quantity);
            }
        }

        $this->apply($invoice, $desired, $recorded, $userId, $originallyPostedAt);
        $invoice->unsetRelation('items');
    }

    /**
     * إلغاء الفاتورة أو حذفها: تعود المواد إلى عهدة من سُجِّلت عليه
     */
    public function release(SalesInvoice $invoice, ?int $userId): void
    {
        if (config('kitchen.enabled')) {
            $this->apply($invoice, [], $this->recorded($invoice), $userId);
        }
    }

    /**
     * هل سُجّل على الفاتورة استهلاك من قبل (طلب طاولة فُصل عن طاولته مثلاً)
     */
    public function isTracked(SalesInvoice $invoice): bool
    {
        return config('kitchen.enabled')
            && KitchenMovement::query()->where('reference_type', $invoice->getMorphClass())->where('reference_id', $invoice->id)->exists();
    }

    /**
     * الوجبة المرتجعة لا تعيد مواد ولا تعكس تكلفة: مادتها صُرفت مصروفاً واستُهلكت فعلاً
     */
    public function markReturn(SalesReturn $return): void
    {
        if (! config('kitchen.enabled')) {
            return;
        }

        $return->loadMissing(['items.product', 'items.invoiceItem']);
        $sections = $this->resolver->map(
            $return->items->filter(fn ($item): bool => $item->sales_invoice_item_id === null)->pluck('product')->filter()->unique('id'),
            $return->cost_center_id ? (int) $return->cost_center_id : null
        );

        foreach ($return->items as $item) {
            $sectionId = $item->sales_invoice_item_id !== null
                ? $item->invoiceItem?->kitchen_section_id
                : ($sections[(int) $item->product_id] ?? null);

            if ($item->kitchen_section_id !== $sectionId) {
                $item->update(['kitchen_section_id' => $sectionId]);
            }
        }
    }

    /**
     * أصناف الأقسام لا يوقف بيعها رصيد المخزن، فتظهر للكاشير متاحة دائماً
     *
     * @param Collection<int, Product> $products
     * @return array<int, int>
     */
    public function preparedProducts(Collection $products, ?int $costCenterId): array
    {
        return config('kitchen.enabled') ? $this->resolver->map($products, $costCenterId) : [];
    }

    protected function recorded(SalesInvoice $invoice): Collection
    {
        return KitchenMovement::query()
            ->where('reference_type', $invoice->getMorphClass())
            ->where('reference_id', $invoice->id)
            ->where('type', MovementType::Sale->value)
            ->orderBy('id')
            ->get();
    }

    /**
     * القسم الذي سُجّل عليه الصنف لا يتغير بتغيّر إعداد الأقسام لاحقاً،
     * وما بيع قبل تعريف القسم يبقى على نظامه القديم عند تعديل فاتورته
     *
     * @return array<int, int|null>
     */
    protected function assignSections(SalesInvoice $invoice, Collection $items, Collection $recorded, ?CarbonInterface $originallyPostedAt): array
    {
        $assigned = [];
        foreach ($recorded->groupBy('sold_product_id') as $productId => $rows) {
            if ((float) $rows->sum('sold_quantity') > KitchenLedger::EPSILON) {
                $assigned[(int) $productId] = (int) $rows->last()->section_id;
            }
        }

        $pending = $items->filter(fn (SalesInvoiceItem $item): bool => $item->product !== null && ! array_key_exists((int) $item->product_id, $assigned));
        $resolved = $this->resolver->map($pending->pluck('product')->unique('id'), $invoice->cost_center_id ? (int) $invoice->cost_center_id : null);

        if ($originallyPostedAt !== null && $resolved !== []) {
            $created = KitchenSection::query()->whereIn('id', array_unique($resolved))->pluck('created_at', 'id');

            foreach ($pending as $item) {
                $productId = (int) $item->product_id;
                $wasPostedWithoutSection = $item->kitchen_section_id === null && $item->created_at <= $originallyPostedAt;

                if (isset($resolved[$productId]) && ($wasPostedWithoutSection || $created[$resolved[$productId]] > $originallyPostedAt)) {
                    unset($resolved[$productId]);
                }
            }
        }

        $assigned += $resolved;

        foreach ($items as $item) {
            $sectionId = $assigned[(int) $item->product_id] ?? null;
            if ($item->kitchen_section_id !== $sectionId) {
                $item->update(['kitchen_section_id' => $sectionId]);
            }
        }

        return $assigned;
    }

    /**
     * @param array<int, array<int, float>> $desired
     */
    protected function apply(SalesInvoice $invoice, array $desired, Collection $recorded, ?int $userId, ?CarbonInterface $originallyPostedAt = null): void
    {
        $changes = [];
        foreach ($recorded->groupBy(['section_id', 'sold_product_id']) as $sectionId => $dishes) {
            foreach ($dishes as $productId => $rows) {
                $changes[$sectionId][$productId] = -(float) $rows->sum('sold_quantity');
            }
        }
        foreach ($desired as $sectionId => $dishes) {
            foreach ($dishes as $productId => $quantity) {
                $changes[$sectionId][$productId] = ($changes[$sectionId][$productId] ?? 0.0) + $quantity;
            }
        }

        $changes = array_filter(array_map(
            fn (array $dishes): array => array_filter($dishes, fn (float $delta): bool => abs($delta) >= KitchenLedger::EPSILON),
            $changes
        ));

        $this->ledger->lock(array_keys($changes));

        foreach ($changes as $sectionId => $dishes) {
            $shift = $originallyPostedAt !== null
                ? $this->ledger->shiftAt($sectionId, $originallyPostedAt)
                : $this->ledger->openShift($sectionId);

            foreach ($dishes as $productId => $delta) {
                if ($delta > 0) {
                    $this->consume($invoice, $sectionId, $shift, $productId, $delta, $userId, $originallyPostedAt ?? Carbon::now());
                } else {
                    $rows = $recorded->where('section_id', $sectionId)->where('sold_product_id', $productId);
                    $this->reverse($invoice, $rows, -$delta, $userId);
                }
            }
        }
    }

    /**
     * خصم وصفة الصنف الحالية. الصنف الذي بلا وصفة يُباع ويظهر في تنبيهات الموديول.
     */
    protected function consume(
        SalesInvoice $invoice,
        int $sectionId,
        ?KitchenShift $shift,
        int $productId,
        float $quantity,
        ?int $userId,
        CarbonInterface $soldAt
    ): void {
        $bom = $this->recipes->activeBom($productId);
        if ($bom === null) {
            return;
        }

        $components = array_values(array_filter($this->recipes->decompose($bom, $quantity), fn (array $c): bool => $c['base_quantity'] > 0));
        $costs = $this->ledger->unitCosts($sectionId, array_column($components, 'product_id'));

        foreach ($components as $index => $component) {
            $this->ledger->record($sectionId, $shift, $component['product_id'], MovementType::Sale, -$component['base_quantity'], $costs[$component['product_id']] ?? 0.0, [
                'sold_product_id' => $productId,
                'sold_quantity'   => $index === 0 ? round($quantity, 6) : 0,
                'is_unattended'   => $shift === null || $shift->opened_at > $soldAt,
                'happened_at'     => $soldAt,
                'reference_type'  => $invoice->getMorphClass(),
                'reference_id'    => $invoice->id,
                'created_by'      => $userId,
            ]);
        }
    }

    /**
     * عكس كمية من صنف بنسبة ما سُجّل فعلاً، بدءاً بآخر وردية سُجّل فيها
     */
    protected function reverse(SalesInvoice $invoice, Collection $rows, float $quantity, ?int $userId): void
    {
        $byShift = $rows->groupBy(fn (KitchenMovement $row): int => (int) $row->shift_id)->sortByDesc(fn (Collection $group): int => (int) $group->max('id'));

        foreach ($byShift as $group) {
            $sold = (float) $group->sum('sold_quantity');
            $taken = min($quantity, $sold);

            if ($taken < KitchenLedger::EPSILON) {
                continue;
            }

            $first = true;
            foreach ($group->groupBy('product_id') as $productId => $materials) {
                $last = $materials->last();
                $this->ledger->record((int) $last->section_id, $last->shift, (int) $productId, MovementType::Sale, -(float) $materials->sum('quantity') * $taken / $sold, (float) $last->unit_cost, [
                    'sold_product_id' => $last->sold_product_id,
                    'sold_quantity'   => $first ? -round($taken, 6) : 0,
                    'is_unattended'   => $last->is_unattended,
                    'happened_at'     => $last->happened_at,
                    'reference_type'  => $invoice->getMorphClass(),
                    'reference_id'    => $invoice->id,
                    'created_by'      => $userId,
                ]);
                $first = false;
            }

            $quantity -= $taken;
        }
    }
}
