<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Services;

use App\Modules\Inventory\Models\Product;
use App\Modules\Kitchen\Enums\MovementType;
use App\Modules\Kitchen\Models\Cook;
use App\Modules\Kitchen\Models\KitchenMovement;
use App\Modules\Kitchen\Models\KitchenSection;
use App\Modules\Kitchen\Models\KitchenSectionItem;
use App\Modules\Kitchen\Models\KitchenShift;
use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * تقارير المتابعة. كل دالة تأخذ نفس المرشحات: date_from وdate_to وcost_center_id وsection_id وcook_id.
 */
class KitchenReportService
{
    /** ما يُعرض من كل تنبيه */
    protected const ALERT_LIMIT = 50;

    public function __construct(
        protected KitchenLedger $ledger,
        protected SectionResolver $resolver,
        protected MaterialPresenter $materials
    ) {}

    /**
     * ما أخذه كل طباخ أو قسم من المواد وأين ذهب
     *
     * @return array{groups: list<array<string, mixed>>, total_issued_value: float}
     */
    public function quantities(array $filters, string $groupBy = 'cook'): array
    {
        $rows = $this->movements($filters)
            ->leftJoin('kit_shifts', 'kit_shifts.id', '=', 'kit_movements.shift_id')
            ->groupBy('kit_movements.section_id', 'kit_shifts.cook_id', 'kit_movements.product_id', 'kit_movements.type')
            ->selectRaw('kit_movements.section_id, kit_shifts.cook_id, kit_movements.product_id, kit_movements.type, SUM(kit_movements.quantity) as quantity, SUM(kit_movements.quantity * kit_movements.unit_cost) as value')
            ->toBase()
            ->get();

        $names = $this->names($rows);
        $described = $this->materials->describe($rows->pluck('product_id')->map(fn ($id): int => (int) $id)->all());

        $groups = $rows
            ->groupBy(fn ($row): string => $groupBy === 'section' ? "s{$row->section_id}" : "c{$row->cook_id}-s{$row->section_id}")
            ->map(function (Collection $group) use ($groupBy, $names, $described): array {
                $first = $group->first();
                $lines = $group->groupBy('product_id')->map(function (Collection $types, int $productId) use ($described): array {
                    $material = $described[$productId] ?? null;
                    $quantity = fn (MovementType $type): float => (float) $types->where('type', $type->value)->sum('quantity');

                    return [
                        'product_id'   => $productId,
                        'product_name' => $material['name'] ?? null,
                        'unit_name'    => $material['unit_name'] ?? null,
                        'issued'       => $this->materials->quantity($material, $quantity(MovementType::Issue)),
                        'consumed'     => $this->materials->quantity($material, -$quantity(MovementType::Sale)),
                        'waste'        => $this->materials->quantity($material, -$quantity(MovementType::Waste)),
                        'hospitality'  => $this->materials->quantity($material, -$quantity(MovementType::Hospitality)),
                        'returned'     => $this->materials->quantity($material, -$quantity(MovementType::Return)),
                        'issued_value' => round((float) $types->where('type', MovementType::Issue->value)->sum('value'), 2),
                    ];
                })->sortByDesc('issued_value')->values();

                return [
                    'cook_id'      => $groupBy === 'cook' && $first->cook_id !== null ? (int) $first->cook_id : null,
                    'cook_name'    => $groupBy === 'cook' ? ($names['cooks'][$first->cook_id] ?? 'بلا طباخ مستلم') : null,
                    'section_id'   => (int) $first->section_id,
                    'section_name' => $names['sections'][$first->section_id] ?? null,
                    'issued_value' => round((float) $lines->sum('issued_value'), 2),
                    'materials'    => $lines->all(),
                ];
            })
            ->sortByDesc('issued_value')
            ->values();

        return ['groups' => $groups->all(), 'total_issued_value' => round((float) $groups->sum('issued_value'), 2)];
    }

    /**
     * الوفر والعجز لكل طباخ من الورديات المغلقة، للمواد الداخلة في الوصفات أو المحددة مهمة.
     * فرق المادة التي مرت بأكثر من طباخ دون جرد يُعرض منفصلاً ولا يُحسب على آخرهم.
     */
    public function variance(array $filters): array
    {
        $shifts = $this->closedShifts($filters)->get();
        $followed = $this->followedMaterials();
        $linesByShift = $this->ledger->linesByShift($shifts->pluck('id')->all());
        $described = $this->materials->describe($this->productIds($linesByShift));

        $cooks = $shifts
            ->groupBy(fn (KitchenShift $shift): string => "{$shift->cook_id}-{$shift->section_id}")
            ->map(function (Collection $group) use ($linesByShift, $followed, $described): array {
                $shift = $group->first();
                $tolerance = (float) $shift->section->tolerance_percent;
                $materials = [];

                foreach ($group as $one) {
                    foreach ($linesByShift[$one->id] as $productId => $line) {
                        if (! isset($followed[$productId])) {
                            continue;
                        }

                        $total = $materials[$productId] ?? ['consumed' => 0.0, 'variance' => 0.0, 'value' => 0.0, 'shared' => 0.0, 'shared_value' => 0.0, 'uncounted' => 0];
                        $total['consumed'] -= $line['sale'];

                        if ($line['variance'] === null) {
                            $total['uncounted']++;
                        } else {
                            $total[$line['is_shared'] ? 'shared' : 'variance'] += $line['variance'];
                            $total[$line['is_shared'] ? 'shared_value' : 'value'] += $line['variance'] * $line['unit_cost'];
                        }

                        $materials[$productId] = $total;
                    }
                }

                $rows = collect($materials)->map(function (array $total, int $productId) use ($described, $tolerance): array {
                    $material = $described[$productId] ?? null;
                    $percent = $total['consumed'] > 0 ? round($total['variance'] / $total['consumed'] * 100, 2) : null;

                    return [
                        'product_id'       => $productId,
                        'product_name'     => $material['name'] ?? null,
                        'unit_name'        => $material['unit_name'] ?? null,
                        'consumed'         => $this->materials->quantity($material, $total['consumed']),
                        'variance'         => $this->materials->quantity($material, $total['variance']),
                        'variance_value'   => round($total['value'], 2) + 0.0,
                        'variance_percent' => $percent,
                        'over_tolerance'   => abs($total['variance']) >= KitchenLedger::EPSILON && ($percent === null || abs($percent) > $tolerance),
                        'shared_variance'  => $this->materials->quantity($material, $total['shared']),
                        'shared_value'     => round($total['shared_value'], 2) + 0.0,
                        'uncounted_shifts' => $total['uncounted'],
                    ];
                })->sortBy('variance_value')->values();

                return [
                    'cook_id'           => $shift->cook_id,
                    'cook_name'         => $shift->cook->name,
                    'section_id'        => $shift->section_id,
                    'section_name'      => $shift->section->name,
                    'tolerance_percent' => $tolerance,
                    'shifts_count'      => $group->count(),
                    'shortage_value'    => round((float) $rows->sum(fn (array $row): float => min(0.0, $row['variance_value'])), 2) + 0.0,
                    'surplus_value'     => round((float) $rows->sum(fn (array $row): float => max(0.0, $row['variance_value'])), 2) + 0.0,
                    'shared_value'      => round((float) $rows->sum('shared_value'), 2) + 0.0,
                    'materials'         => $rows->all(),
                ];
            })
            ->sortBy('shortage_value')
            ->values();

        return [
            'cooks'          => $cooks->all(),
            'shortage_value' => round((float) $cooks->sum('shortage_value'), 2) + 0.0,
            'surplus_value'  => round((float) $cooks->sum('surplus_value'), 2) + 0.0,
        ];
    }

    /**
     * سطور وردية واحدة كاملة: الاستلام والحركات والمتوقع والمجرود
     */
    public function shiftLines(KitchenShift $shift): array
    {
        $lines = $this->ledger->linesByShift([$shift->id])[$shift->id];
        $followed = $this->followedMaterials();
        $described = $this->materials->describe(array_keys($lines), $shift->section_id);

        return collect($lines)->map(function (array $line, int $productId) use ($described, $followed): array {
            $material = $described[$productId] ?? null;

            return [
                'product_id'     => $productId,
                'product_name'   => $material['name'] ?? null,
                'unit_id'        => $material['unit_id'] ?? null,
                'unit_name'      => $material['unit_name'] ?? null,
                'opening'        => $this->materials->quantity($material, $line['opening']),
                'issued'         => $this->materials->quantity($material, $line['issue']),
                'consumed'       => $this->materials->quantity($material, -$line['sale']),
                'waste'          => $this->materials->quantity($material, -$line['waste']),
                'hospitality'    => $this->materials->quantity($material, -$line['hospitality']),
                'returned'       => $this->materials->quantity($material, -$line['return']),
                'expected'       => $this->materials->quantity($material, $line['expected']),
                'counted'        => $this->materials->quantity($material, $line['counted']),
                'variance'       => $this->materials->quantity($material, $line['variance']),
                'variance_value' => $line['variance'] !== null ? round($line['variance'] * $line['unit_cost'], 2) + 0.0 : null,
                'gap'            => $this->materials->quantity($material, $line['gap']),
                'is_shared'      => $line['is_shared'],
                'is_followed'    => isset($followed[$productId]),
            ];
        })->sortBy([['is_followed', 'desc'], ['product_name', 'asc']])->values()->all();
    }

    /**
     * تكلفة ما صُرف للقسم مقابل صافي مبيعات أصنافه، وقيمة ما بقي فيه الآن
     */
    public function sectionCosts(array $filters): array
    {
        $sections = $this->sections($filters);
        $values = $this->movements($filters)
            ->groupBy('kit_movements.section_id', 'kit_movements.type')
            ->selectRaw('kit_movements.section_id, kit_movements.type, SUM(kit_movements.quantity * kit_movements.unit_cost) as value')
            ->toBase()
            ->get()
            ->groupBy('section_id');

        $sales = $this->netSales('sales_invoice_items', 'sales_invoices', 'sales_invoice_id', 'invoice_date', $filters);
        $returns = $this->netSales('sales_return_items', 'sales_returns', 'sales_return_id', 'return_date', $filters);

        $rows = $sections->map(function (KitchenSection $section) use ($values, $sales, $returns): array {
            $value = fn (MovementType $type): float => (float) ($values[$section->id] ?? collect())->where('type', $type->value)->sum('value');
            $expense = $value(MovementType::Issue) + $value(MovementType::Return);
            $revenue = (float) ($sales[$section->id] ?? 0) - (float) ($returns[$section->id] ?? 0);
            $stock = $this->ledger->stock($section->id);
            $costs = $this->ledger->unitCosts($section->id, array_keys($stock));

            return [
                'section_id'       => $section->id,
                'section_name'     => $section->name,
                'cost_center_name' => $section->costCenter?->name,
                'expense'          => round($expense, 2) + 0.0,
                'sales'            => round($revenue, 2) + 0.0,
                'expense_percent'  => $revenue > 0 ? round($expense / $revenue * 100, 1) : null,
                'recipe_cost'      => round(-$value(MovementType::Sale), 2) + 0.0,
                'waste'            => round(-$value(MovementType::Waste), 2) + 0.0,
                'hospitality'      => round(-$value(MovementType::Hospitality), 2) + 0.0,
                'remaining_value'  => round((float) collect($stock)->map(fn (float $quantity, int $id): float => $quantity * ($costs[$id] ?? 0.0))->sum(), 2) + 0.0,
            ];
        })->values();

        return [
            'sections' => $rows->all(),
            'totals'   => collect(['expense', 'sales', 'recipe_cost', 'waste', 'hospitality', 'remaining_value'])
                ->mapWithKeys(fn (string $key): array => [$key => round((float) $rows->sum($key), 2) + 0.0])->all(),
        ];
    }

    /**
     * التالف والضيافة والإرجاع، كل عملية بسطر
     */
    public function losses(array $filters): array
    {
        $movements = $this->movements($filters)
            ->whereIn('kit_movements.type', MovementType::manualValues())
            ->with(['section', 'shift.cook', 'product', 'soldProduct', 'creator'])
            ->orderByDesc('kit_movements.id')
            ->select('kit_movements.*')
            ->get();

        $described = $this->materials->describe([...$movements->pluck('product_id')->all(), ...$movements->pluck('sold_product_id')->filter()->all()]);

        $rows = $movements->groupBy('reference_id')->map(function (Collection $group) use ($described): array {
            $first = $group->sortBy('id')->first();
            $productId = $first->sold_product_id ?? $first->product_id;
            $material = $described[$productId] ?? null;

            return [
                'id'           => $first->id,
                'type'         => ['value' => $first->type->value, 'label' => $first->type->label()],
                'section_name' => $first->section->name,
                'cook_name'    => $first->shift?->cook->name,
                'product_name' => $material['name'] ?? null,
                'unit_name'    => $material['unit_name'] ?? null,
                'quantity'     => $this->materials->quantity($material, $first->sold_product_id !== null ? (float) $first->sold_quantity : -(float) $first->quantity),
                'value'        => round((float) $group->sum(fn (KitchenMovement $row): float => -(float) $row->quantity * (float) $row->unit_cost), 2),
                'notes'        => $first->notes,
                'happened_at'  => $first->happened_at->toIso8601String(),
                'user_name'    => $first->creator?->name,
                'can_delete'   => $first->type !== MovementType::Return && ($first->shift === null || $first->shift->isOpen()),
            ];
        })->values();

        return [
            'rows'   => $rows->all(),
            'totals' => collect(MovementType::manualValues())
                ->mapWithKeys(fn (string $type): array => [$type => round((float) $rows->where('type.value', $type)->sum('value'), 2)])->all(),
        ];
    }

    /**
     * ما يجعل أرقام المتابعة ناقصة أو يحتاج مراجعة
     */
    public function alerts(array $filters): array
    {
        $sections = $this->sections($filters)->where('is_active', true);
        $dishes = $sections->mapWithKeys(fn (KitchenSection $section): array => [$section->id => $this->resolver->dishes($section)]);
        $recipes = DB::table('inventory_boms')->where('is_active', true)->whereNull('deleted_at')->pluck('product_id', 'product_id');
        $alerts = [];

        foreach ($sections as $section) {
            foreach ($dishes[$section->id]->where('is_active', true)->whereNotIn('id', $recipes->keys())->take(self::ALERT_LIMIT) as $dish) {
                $alerts[] = $this->alert('dish_without_recipe', $section->name, "الصنف ({$dish->name}) بلا وصفة، فبيعه لا يُخصم من القسم.");
            }

            $stock = array_filter($this->ledger->stock($section->id), fn (float $quantity): bool => $quantity < -KitchenLedger::EPSILON);
            $described = $this->materials->describe(array_keys($stock), $section->id);
            foreach ($stock as $productId => $quantity) {
                $material = $described[$productId] ?? null;
                $alerts[] = $this->alert('negative_stock', $section->name, "المباع من ({$material['name']}) أكثر من المستلم بـ {$this->materials->quantity($material, -$quantity)} {$material['unit_name']}: صرف لم يُسجَّل أو وصفة غير دقيقة.");
            }

            $open = $this->ledger->openShift($section->id);
            if ($open !== null && $open->opened_at < Carbon::now()->subDay()) {
                $alerts[] = $this->alert('long_shift', $section->name, "عهدة ({$open->cook->name}) مفتوحة منذ {$open->opened_at->format('Y-m-d H:i')} دون جرد.");
            }
        }

        if (empty($filters['section_id']) && $sections->isNotEmpty()) {
            $mapped = $dishes->flatten()->pluck('id')->all();
            $orphans = Product::query()
                ->where('is_active', true)->where('can_be_sold', true)
                ->where('inventory_policy', Product::POLICY_AUTO_DEDUCT_BOM)
                ->where('type', '!=', Product::TYPE_SERVICE)
                ->whereNotIn('id', $mapped)
                ->limit(self::ALERT_LIMIT)
                ->get();

            foreach (array_diff_key($orphans->keyBy('id')->all(), $this->resolver->map($orphans, null)) as $dish) {
                $alerts[] = $this->alert('dish_without_section', null, "الصنف ({$dish->name}) له وصفة ولا يتبع أي قسم، فمواده تُخصم من المخزن مباشرة.");
            }
        }

        $sales = $this->movements($filters)
            ->where('kit_movements.type', MovementType::Sale->value)
            ->where('kit_movements.sold_quantity', '>', 0);

        foreach ((clone $sales)->where('is_unattended', true)->groupBy('kit_movements.section_id')
            ->selectRaw('kit_movements.section_id, COUNT(DISTINCT reference_id) as total')->toBase()->pluck('total', 'section_id') as $sectionId => $total) {
            $alerts[] = $this->alert('unattended_sales', $sections->firstWhere('id', $sectionId)?->name, "{$total} فاتورة بيعت ولم يكن في القسم طباخ مستلم.");
        }

        $crossCenter = (clone $sales)
            ->where('kit_movements.reference_type', (new SalesInvoice())->getMorphClass())
            ->join('sales_invoices', 'sales_invoices.id', '=', 'kit_movements.reference_id')
            ->whereRaw('(sales_invoices.cost_center_id IS NULL OR sales_invoices.cost_center_id <> kit_sections.cost_center_id)')
            ->groupBy('kit_movements.section_id')
            ->selectRaw('kit_movements.section_id, COUNT(DISTINCT kit_movements.reference_id) as total')->toBase()->pluck('total', 'section_id');

        foreach ($crossCenter as $sectionId => $total) {
            $alerts[] = $this->alert('cross_center_sales', $sections->firstWhere('id', $sectionId)?->name, "{$total} فاتورة إيرادها على مركز تكلفة غير مركز القسم.");
        }

        return $alerts;
    }

    protected function alert(string $type, ?string $sectionName, string $message): array
    {
        return ['type' => $type, 'section_name' => $sectionName, 'message' => $message];
    }

    protected function movements(array $filters): Builder
    {
        return KitchenMovement::query()
            ->join('kit_sections', 'kit_sections.id', '=', 'kit_movements.section_id')
            ->when(! empty($filters['date_from']), fn ($q) => $q->where('kit_movements.happened_at', '>=', Carbon::parse($filters['date_from'])->startOfDay()))
            ->when(! empty($filters['date_to']), fn ($q) => $q->where('kit_movements.happened_at', '<=', Carbon::parse($filters['date_to'])->endOfDay()))
            ->when(! empty($filters['section_id']), fn ($q) => $q->where('kit_movements.section_id', $filters['section_id']))
            ->when(! empty($filters['cost_center_id']), fn ($q) => $q->where('kit_sections.cost_center_id', $filters['cost_center_id']))
            ->when(! empty($filters['cook_id']), fn ($q) => $q->whereIn('kit_movements.shift_id', KitchenShift::query()->where('cook_id', $filters['cook_id'])->select('id')));
    }

    protected function closedShifts(array $filters): Builder
    {
        return KitchenShift::query()
            ->with(['cook', 'section'])
            ->whereNotNull('closed_at')
            ->when(! empty($filters['date_from']), fn ($q) => $q->where('closed_at', '>=', Carbon::parse($filters['date_from'])->startOfDay()))
            ->when(! empty($filters['date_to']), fn ($q) => $q->where('closed_at', '<=', Carbon::parse($filters['date_to'])->endOfDay()))
            ->when(! empty($filters['section_id']), fn ($q) => $q->where('section_id', $filters['section_id']))
            ->when(! empty($filters['cook_id']), fn ($q) => $q->where('cook_id', $filters['cook_id']))
            ->when(! empty($filters['cost_center_id']), fn ($q) => $q->whereHas('section', fn ($s) => $s->where('cost_center_id', $filters['cost_center_id'])));
    }

    protected function sections(array $filters): Collection
    {
        return KitchenSection::query()
            ->with('costCenter')
            ->when(! empty($filters['section_id']), fn ($q) => $q->whereKey($filters['section_id']))
            ->when(! empty($filters['cost_center_id']), fn ($q) => $q->where('cost_center_id', $filters['cost_center_id']))
            ->orderBy('id')
            ->get();
    }

    /**
     * صافي المبيعات بعد خصم السطر ونصيبه من خصم المستند، دون الضريبة، بالعملة الأساسية
     *
     * @return array<int, float>
     */
    protected function netSales(string $items, string $documents, string $foreignKey, string $dateColumn, array $filters): array
    {
        // المرتجع يخزّن مجموعه قبل خصم السطور، فالمقارنة بالخاضع للضريبة تعطي الصافي في الحالتين
        $lineTotals = "(SELECT SUM(x.subtotal) FROM {$items} x WHERE x.{$foreignKey} = {$documents}.id AND x.deleted_at IS NULL)";

        return DB::table($items)
            ->join($documents, "{$documents}.id", '=', "{$items}.{$foreignKey}")
            ->whereNull("{$items}.deleted_at")
            ->whereNull("{$documents}.deleted_at")
            ->whereNotNull("{$items}.kitchen_section_id")
            ->where("{$documents}.posting_status", 'posted')
            ->when(! empty($filters['date_from']), fn ($q) => $q->where("{$documents}.{$dateColumn}", '>=', Carbon::parse($filters['date_from'])->startOfDay()))
            ->when(! empty($filters['date_to']), fn ($q) => $q->where("{$documents}.{$dateColumn}", '<=', Carbon::parse($filters['date_to'])->endOfDay()))
            ->groupBy("{$items}.kitchen_section_id")
            ->selectRaw("{$items}.kitchen_section_id as section_id, SUM({$items}.subtotal * COALESCE({$documents}.taxable_amount / NULLIF({$lineTotals}, 0), 1) * COALESCE(NULLIF({$documents}.exchange_rate, 0), 1)) as total")
            ->pluck('total', 'section_id')
            ->map(fn ($total): float => (float) $total)
            ->all();
    }

    /**
     * المواد التي للفرق فيها معنى: داخلة في وصفة أو محددة مهمة. غيرها يُتابع بالكمية فقط.
     *
     * @return array<int, true>
     */
    protected function followedMaterials(): array
    {
        $important = KitchenSectionItem::query()->where('role', KitchenSectionItem::ROLE_COUNT)->pluck('product_id')->all();

        return array_fill_keys([...$this->resolver->recipeMaterialIds(), ...$important], true);
    }

    /**
     * @return array{cooks: array<int, string>, sections: array<int, string>}
     */
    protected function names(Collection $rows): array
    {
        return [
            'cooks'    => Cook::withTrashed()->whereIn('id', $rows->pluck('cook_id')->filter()->unique())->pluck('name', 'id')->all(),
            'sections' => KitchenSection::withTrashed()->whereIn('id', $rows->pluck('section_id')->unique())->pluck('name', 'id')->all(),
        ];
    }

    protected function productIds(array $linesByShift): array
    {
        $ids = [];
        foreach ($linesByShift as $lines) {
            $ids += $lines;
        }

        return array_keys($ids);
    }
}
