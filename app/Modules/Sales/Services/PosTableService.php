<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\Unit;
use App\Modules\Sales\Models\PosTable;
use App\Modules\Sales\Models\PosTerminal;
use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PosTableService
{
    public function __construct(
        protected SalesInvoiceService $salesInvoiceService
    ) {}

    /**
     * جلب طاولات نقطة البيع مع الحالة الحية لكل طاولة (مشغولة/متاحة + ملخص الطلب المفتوح)
     *
     * @return Collection<int, PosTable>
     */
    public function listForTerminal(PosTerminal $terminal, bool $onlyActive = false): Collection
    {
        $query = PosTable::query()
            ->where('pos_terminal_id', $terminal->id)
            ->with($this->tableRelations())
            ->ordered();

        if ($onlyActive) {
            $query->active();
        }

        return $query->get();
    }

    /**
     * توليد مجموعة طاولات سريعة لنقطة البيع بضغطة واحدة مع تخطي الأسماء الموجودة مسبقاً
     *
     * @param  array<string, mixed>  $data
     * @return Collection<int, PosTable>
     */
    public function bulkGenerate(PosTerminal $terminal, array $data, int $userId): Collection
    {
        return DB::transaction(function () use ($terminal, $data, $userId): Collection {
            $count = (int) $data['count'];
            $prefix = trim((string) ($data['prefix'] ?? 'طاولة'));
            if ($prefix === '') {
                $prefix = 'طاولة';
            }

            $startNumber = max(1, (int) ($data['start_number'] ?? 1));
            $section = isset($data['section']) && trim((string) $data['section']) !== ''
                ? trim((string) $data['section'])
                : null;
            $capacity = max(1, (int) ($data['capacity'] ?? 4));

            $maxSort = (int) PosTable::where('pos_terminal_id', $terminal->id)->max('sort_order');
            $existingNames = PosTable::where('pos_terminal_id', $terminal->id)
                ->pluck('name')
                ->map(static fn ($name): string => mb_strtolower(trim((string) $name)))
                ->flip();

            $createdIds = [];
            $sortOrder = $maxSort;

            for ($i = 0; $i < $count; $i++) {
                $num = $startNumber + $i;
                $name = "{$prefix} {$num}";
                $normalized = mb_strtolower($name);

                if ($existingNames->has($normalized)) {
                    continue;
                }

                $sortOrder++;
                $code = 'T-' . str_pad((string) $num, 2, '0', STR_PAD_LEFT);

                $table = PosTable::create([
                    'pos_terminal_id' => $terminal->id,
                    'name' => $name,
                    'code' => $code,
                    'section' => $section,
                    'capacity' => $capacity,
                    'sort_order' => $sortOrder,
                    'is_active' => true,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);

                $existingNames->put($normalized, true);
                $createdIds[] = $table->id;
            }

            if ($createdIds === []) {
                return new Collection();
            }

            return PosTable::whereIn('id', $createdIds)
                ->with($this->tableRelations())
                ->ordered()
                ->get();
        });
    }

    /**
     * فتح طاولة فارغة أو دمج أصناف جديدة ذرياً على طاولة مشغولة (مع قفل يمنع تكرار الفواتير)
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function assignOrAppendOrder(PosTable $table, array $data, int $userId): array
    {
        return DB::transaction(function () use ($table, $data, $userId): array {
            /** @var PosTable $lockedTable */
            $lockedTable = PosTable::whereKey($table->id)->lockForUpdate()->firstOrFail();

            if (! $lockedTable->is_active) {
                throw new RuntimeException('هذه الطاولة معطّلة حالياً ولا يمكن تسجيل طلبات عليها.');
            }

            $incomingItems = array_values(array_map(static function (array $item): array {
                // خصم العروض يُحسب عند التحصيل، فتُحفظ الطاولة بالسعر الأصلي ويندمج الصنف مع مثله
                if (! empty($item['loyalty_offer_id'])) {
                    $item['discount_type'] = 'fixed';
                    $item['discount_value'] = 0;
                }

                return [
                    'product_id' => (int) $item['product_id'],
                    'unit_id' => isset($item['unit_id']) && $item['unit_id'] !== null ? (int) $item['unit_id'] : null,
                    'quantity' => round((float) $item['quantity'], 4),
                    'unit_price' => round((float) $item['unit_price'], 2),
                    'discount_type' => $item['discount_type'] ?? 'fixed',
                    'discount_value' => isset($item['discount_value']) ? round((float) $item['discount_value'], 2) : 0.0,
                    'tax_rate' => isset($item['tax_rate']) ? (float) $item['tax_rate'] : 0.0,
                    'options' => $item['options'] ?? null,
                    'notes' => isset($item['notes']) && trim((string) $item['notes']) !== '' ? trim((string) $item['notes']) : null,
                ];
            }, $data['items'] ?? []));

            $resolvedAddedItems = $this->resolveAddedItemsSummary($incomingItems);

            /** @var SalesInvoice|null $existingDraft */
            $existingDraft = SalesInvoice::with('items')
                ->where('pos_table_id', $lockedTable->id)
                ->where('status', 'draft')
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if (! $existingDraft) {
                $createPayload = [
                    'shift_id' => (int) $data['shift_id'],
                    'pos_table_id' => $lockedTable->id,
                    'table_label' => $lockedTable->name,
                    'channel' => 'pos',
                    'order_type' => 'dine_in',
                    'partner_id' => $data['partner_id'] ?? null,
                    'customer_name_text' => $data['customer_name_text'] ?? null,
                    'discount_type' => $data['discount_type'] ?? 'fixed',
                    'discount_value' => $data['discount_value'] ?? 0,
                    'service_charge' => $data['service_charge'] ?? 0,
                    'delivery_fee' => $data['delivery_fee'] ?? 0,
                    'notes' => $data['notes'] ?? null,
                    'items' => $incomingItems,
                    'payments' => [],
                    'auto_post' => false,
                ];

                $invoice = $this->salesInvoiceService->create($createPayload, $userId);
                $action = 'opened';
            } else {
                $mergedItems = $existingDraft->items->map(static fn ($item): array => [
                    'id' => $item->id,
                    'product_id' => (int) $item->product_id,
                    'unit_id' => $item->unit_id !== null ? (int) $item->unit_id : null,
                    'quantity' => round((float) $item->quantity, 4),
                    'unit_price' => round((float) $item->unit_price, 2),
                    'discount_type' => $item->discount_type ?? 'fixed',
                    'discount_value' => round((float) $item->discount_value, 2),
                    'tax_rate' => (float) $item->tax_rate,
                    'options' => $item->options,
                    'notes' => $item->notes,
                ])->values()->all();

                foreach ($incomingItems as $newItem) {
                    $matchedIndex = null;

                    foreach ($mergedItems as $idx => $existingLine) {
                        $sameProduct = (int) $existingLine['product_id'] === (int) $newItem['product_id'];
                        $sameUnit = ($existingLine['unit_id'] ?? null) === ($newItem['unit_id'] ?? null);
                        $samePrice = abs((float) $existingLine['unit_price'] - (float) $newItem['unit_price']) < 0.005;
                        $sameDiscount = ($existingLine['discount_type'] ?? 'fixed') === ($newItem['discount_type'] ?? 'fixed')
                            && abs((float) $existingLine['discount_value'] - (float) $newItem['discount_value']) < 0.005;
                        $sameNotes = trim((string) ($existingLine['notes'] ?? '')) === trim((string) ($newItem['notes'] ?? ''));

                        if ($sameProduct && $sameUnit && $samePrice && $sameDiscount && $sameNotes) {
                            $matchedIndex = $idx;
                            break;
                        }
                    }

                    if ($matchedIndex !== null) {
                        $mergedItems[$matchedIndex]['quantity'] = round(
                            (float) $mergedItems[$matchedIndex]['quantity'] + (float) $newItem['quantity'],
                            4
                        );
                    } else {
                        $mergedItems[] = $newItem;
                    }
                }

                $combinedNotes = $existingDraft->notes;
                $incomingNotes = isset($data['notes']) ? trim((string) $data['notes']) : '';
                if ($incomingNotes !== '') {
                    $combinedNotes = $combinedNotes
                        ? "{$combinedNotes}\n{$incomingNotes}"
                        : $incomingNotes;
                }

                $updatePayload = [
                    'pos_table_id' => $lockedTable->id,
                    'table_label' => $lockedTable->name,
                    'order_type' => 'dine_in',
                    'notes' => $combinedNotes,
                    'items' => $mergedItems,
                ];

                if (! empty($data['customer_name_text']) && empty($existingDraft->customer_name_text)) {
                    $updatePayload['customer_name_text'] = $data['customer_name_text'];
                }

                $invoice = $this->salesInvoiceService->update($existingDraft, $updatePayload, $userId);
                $action = 'appended';
            }

            $lockedTable->load($this->tableRelations());

            return [
                'action' => $action,
                'table' => $lockedTable,
                'invoice' => $invoice,
                'added_items' => $resolvedAddedItems,
            ];
        });
    }

    /**
     * نقل طلب طاولة مفتوحة إلى طاولة فارغة أخرى داخل نفس نقطة البيع مع قفل مرتّب لمنع التعارض
     *
     * @return array<string, mixed>
     */
    public function transferOrder(PosTable $fromTable, int $targetTableId, int $userId): array
    {
        if ((int) $fromTable->id === $targetTableId) {
            throw new RuntimeException('لا يمكن نقل الطلب إلى نفس الطاولة.');
        }

        return DB::transaction(function () use ($fromTable, $targetTableId, $userId): array {
            $ids = [(int) $fromTable->id, $targetTableId];
            sort($ids);

            $locked = PosTable::whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var PosTable|null $source */
            $source = $locked->get((int) $fromTable->id);
            /** @var PosTable|null $target */
            $target = $locked->get($targetTableId);

            if (! $source || ! $target) {
                throw new RuntimeException('إحدى الطاولتين غير موجودة بالنظام.');
            }

            if ((int) $source->pos_terminal_id !== (int) $target->pos_terminal_id) {
                throw new RuntimeException('لا يمكن نقل الطلب بين طاولتين تابعتين لنقطتَي بيع مختلفتين.');
            }

            if (! $target->is_active) {
                throw new RuntimeException('الطاولة المستهدفة معطّلة حالياً.');
            }

            /** @var SalesInvoice|null $sourceDraft */
            $sourceDraft = SalesInvoice::where('pos_table_id', $source->id)
                ->where('status', 'draft')
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if (! $sourceDraft) {
                throw new RuntimeException('لا يوجد طلب مفتوح على الطاولة المصدر لنقله.');
            }

            $targetHasDraft = SalesInvoice::where('pos_table_id', $target->id)
                ->where('status', 'draft')
                ->lockForUpdate()
                ->exists();

            if ($targetHasDraft) {
                throw new RuntimeException("الطاولة ({$target->name}) مشغولة حالياً بطلب مفتوح، يرجى اختيار طاولة متاحة.");
            }

            $sourceDraft->update([
                'pos_table_id' => $target->id,
                'table_label' => $target->name,
                'order_type' => 'dine_in',
                'updated_by' => $userId,
            ]);

            $source->load($this->tableRelations());
            $target->load($this->tableRelations());

            return [
                'from_table' => $source,
                'to_table' => $target,
                'invoice' => $this->salesInvoiceService->find((int) $sourceDraft->id),
            ];
        });
    }

    /**
     * تجهيز ملخص الأصناف المضافة حديثاً فقط لطباعة بون المطبخ (Kitchen Ticket)
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    protected function resolveAddedItemsSummary(array $items): array
    {
        $productIds = array_values(array_unique(array_column($items, 'product_id')));
        $unitIds = array_values(array_unique(array_filter(array_column($items, 'unit_id'))));

        $productsMap = Product::withTrashed()
            ->whereIn('id', $productIds)
            ->pluck('name', 'id');

        $unitsMap = $unitIds !== []
            ? Unit::withTrashed()->whereIn('id', $unitIds)->pluck('name', 'id')
            : collect();

        return array_map(static function (array $item) use ($productsMap, $unitsMap): array {
            $productId = (int) $item['product_id'];
            $unitId = $item['unit_id'] !== null ? (int) $item['unit_id'] : null;

            return [
                'product_id' => $productId,
                'product_name' => (string) ($productsMap->get($productId) ?? "صنف #{$productId}"),
                'unit_id' => $unitId,
                'unit_name' => $unitId !== null ? ($unitsMap->get($unitId) ?: null) : null,
                'quantity' => (float) $item['quantity'],
                'notes' => $item['notes'] ?? null,
            ];
        }, $items);
    }

    /**
     * @return array<int|string, mixed>
     */
    public function tableRelations(): array
    {
        return [
            'activeOrder' => static function ($query): void {
                $query->with(['partner:id,name', 'creator:id,full_name,username'])
                    ->withCount('items')
                    ->withSum('items', 'quantity');
            },
        ];
    }
}
