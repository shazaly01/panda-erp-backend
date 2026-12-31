<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services;

use App\Modules\Loyalty\Enums\OfferAudience;
use App\Modules\Loyalty\Enums\OfferItemRole;
use App\Modules\Loyalty\Enums\OfferType;
use App\Modules\Loyalty\Models\Offer;
use App\Modules\Loyalty\Models\OfferItem;
use App\Modules\Sales\Models\SalesInvoiceItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OfferService
{
    /** أدوار السطور كما ترسلها الشاشة => دورها في العرض */
    public const ITEM_KEYS = [
        'targets'   => OfferItemRole::Target,
        'buy_items' => OfferItemRole::Buy,
        'gift'      => OfferItemRole::Gift,
    ];

    public function create(array $data, int $userId): Offer
    {
        return DB::transaction(function () use ($data, $userId): Offer {
            $offer = Offer::create($this->attributes($data) + ['created_by' => $userId, 'updated_by' => $userId]);
            $this->syncContent($offer, $data);

            return $offer;
        });
    }

    /**
     * العرض المستخدم لا يتغير محتواه لأن فواتير سابقة حُسبت به. يبقى متاحاً اسمه ونهايته وعدده الكلي وملاحظاته
     */
    public function update(Offer $offer, array $data, int $userId): Offer
    {
        return DB::transaction(function () use ($offer, $data, $userId): Offer {
            // القفل يمنع بيعاً متزامناً من استخدام العرض أثناء تغيير محتواه
            $offer = Offer::query()->whereKey($offer->id)->lockForUpdate()->firstOrFail();
            $offer->fill($this->attributes($data) + ['updated_by' => $userId]);

            if (! $this->isUsed($offer)) {
                $offer->save();
                $this->syncContent($offer, $data);

                return $offer->fresh();
            }

            if ($offer->isDirty(['type', 'discount_type', 'discount_value', 'audience', 'code', 'starts_at', 'max_per_invoice', 'max_per_member'])
                || $this->contentDiffers($offer, $data)) {
                throw ValidationException::withMessages(['offer' => ['استُخدم هذا العرض في فواتير، فلا يتغير محتواه. أوقفه وانسخه بالتعديل المطلوب.']]);
            }

            if ($offer->isDirty('ends_at') && $offer->ends_at?->isPast()) {
                throw ValidationException::withMessages(['ends_at' => ['لإنهاء عرض مستخدم الآن استعمل زر الإيقاف.']]);
            }

            $offer->save();

            return $offer->fresh();
        });
    }

    /**
     * نسخة تبدأ غداً بمدة العرض الأصلي نفسها، ليراجعها المستخدم ويعدّلها قبل أن تعمل
     */
    public function duplicate(Offer $offer, int $userId): Offer
    {
        return DB::transaction(function () use ($offer, $userId): Offer {
            $copy = $offer->replicate(['stopped_at', 'created_by', 'updated_by']);
            $copy->fill([
                'name'       => mb_substr("نسخة من {$offer->name}", 0, 150),
                'starts_at'  => now()->addDay()->startOfDay(),
                'ends_at'    => $offer->ends_at !== null
                    ? now()->addDay()->startOfDay()->addSeconds((int) $offer->starts_at->diffInSeconds($offer->ends_at))
                    : null,
                'created_by' => $userId,
                'updated_by' => $userId,
            ])->save();

            foreach ($offer->items as $item) {
                $copy->items()->create($item->only(['role', 'product_id', 'category_id', 'product_unit_id', 'quantity']));
            }
            $copy->segments()->sync($offer->segments->pluck('id'));

            return $copy;
        });
    }

    public function stop(Offer $offer, int $userId): Offer
    {
        if ($offer->stopped_at === null) {
            $offer->update(['stopped_at' => now(), 'updated_by' => $userId]);
        }

        return $offer;
    }

    public function delete(Offer $offer): void
    {
        DB::transaction(function () use ($offer): void {
            $offer = Offer::query()->whereKey($offer->id)->lockForUpdate()->firstOrFail();

            if ($this->isUsed($offer)) {
                throw ValidationException::withMessages(['offer' => ['استُخدم هذا العرض في فواتير، فلا يُحذف. أوقفه بدلاً من ذلك.']]);
            }

            $offer->delete();
        });
    }

    public function isUsed(Offer $offer): bool
    {
        return $offer->uses()->exists()
            || SalesInvoiceItem::withTrashed()->where('loyalty_offer_id', $offer->id)->exists();
    }

    /**
     * عرض غير محفوظ لحساب أثره قبل حفظه
     */
    public function draft(array $data): Offer
    {
        $offer = new Offer($this->attributes($data));
        $offer->setRelation('items', $offer->newCollection());

        foreach ($this->itemRows($data) as $row) {
            $offer->items->push(new OfferItem($row));
        }
        $offer->items->load(['product', 'category', 'productUnit.unit']);

        return $offer;
    }

    protected function attributes(array $data): array
    {
        $isPrice = $data['type'] === OfferType::Price->value;
        $forMembers = $data['audience'] !== OfferAudience::Everyone->value;
        $code = trim((string) ($data['code'] ?? ''));

        return [
            'name'            => $data['name'],
            'type'            => $data['type'],
            'discount_type'   => $isPrice ? $data['discount_type'] : null,
            'discount_value'  => $isPrice ? $data['discount_value'] : null,
            'audience'        => $data['audience'],
            'code'            => $code !== '' ? $code : null,
            'starts_at'       => $data['starts_at'],
            'ends_at'         => $data['ends_at'] ?? null,
            'max_per_invoice' => $isPrice ? null : ($data['max_per_invoice'] ?? null),
            'max_per_member'  => $forMembers ? ($data['max_per_member'] ?? null) : null,
            'max_uses'        => $data['max_uses'] ?? null,
            'notes'           => $data['notes'] ?? null,
        ];
    }

    protected function syncContent(Offer $offer, array $data): void
    {
        $offer->items()->delete();
        $offer->items()->createMany($this->itemRows($data));
        $offer->segments()->sync($offer->audience === OfferAudience::Segments ? $data['segment_ids'] : []);
    }

    protected function contentDiffers(Offer $offer, array $data): bool
    {
        $normalize = fn (array $row): string => json_encode([
            $row['role'] instanceof OfferItemRole ? $row['role']->value : $row['role'],
            (int) $row['product_id'],
            (int) $row['category_id'],
            (int) $row['product_unit_id'],
            round((float) $row['quantity'], 4),
        ]);

        $saved = $offer->items->map(fn (OfferItem $item): string => $normalize($item->only(['role', 'product_id', 'category_id', 'product_unit_id', 'quantity'])))->sort()->values()->all();
        $sent = collect($this->itemRows($data))->map($normalize)->sort()->values()->all();

        $segmentIds = $offer->audience === OfferAudience::Segments ? array_map('intval', $data['segment_ids']) : [];
        $savedSegmentIds = $offer->segments->pluck('id')->all();

        return $saved !== $sent || array_diff($segmentIds, $savedSegmentIds) !== [] || array_diff($savedSegmentIds, $segmentIds) !== [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function itemRows(array $data): array
    {
        $keys = $data['type'] === OfferType::Price->value ? ['targets'] : ['buy_items', 'gift'];
        $rows = [];

        foreach ($keys as $key) {
            $items = $key === 'gift' ? [$data['gift']] : $data[$key];

            foreach ($items as $item) {
                $rows[] = [
                    'role'            => self::ITEM_KEYS[$key],
                    'product_id'      => $item['product_id'] ?? null,
                    'category_id'     => $item['category_id'] ?? null,
                    'product_unit_id' => $item['product_unit_id'] ?? null,
                    'quantity'        => $item['quantity'] ?? 1,
                ];
            }
        }

        return $rows;
    }
}
