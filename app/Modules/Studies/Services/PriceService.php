<?php

declare(strict_types=1);

namespace App\Modules\Studies\Services;

use App\Modules\Studies\Enums\PriceStatus;
use App\Modules\Studies\Models\DollarRate;
use App\Modules\Studies\Models\Item;
use App\Modules\Studies\Models\Price;
use App\Modules\Studies\Models\Study;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PriceService
{
    public function __construct(
        protected PriceBook $priceBook,
        protected StudyReadiness $readiness
    ) {}

    /**
     * أسعار جديدة دفعة واحدة، كما يأخذها صاحب النظام من مكالمة واحدة مع المورد
     *
     * @param array<int, array<string, mixed>> $rows
     * @return Collection<int, Price>
     */
    public function record(array $rows): Collection
    {
        return DB::transaction(function () use ($rows): Collection {
            $items = Item::query()->whereIn('id', array_column($rows, 'item_id'))->get()->keyBy('id');
            $firstRateDate = DollarRate::query()->min('rate_date');

            return collect($rows)->map(function (array $row, int $index) use ($items, $firstRateDate): Price {
                $date = $row['price_date'] ?? today()->toDateString();

                // بدون دولار يوم السعر لا يمكن تقديره بعد تغير الدولار
                if ($row['status'] === PriceStatus::Confirmed->value && $items[$row['item_id']]->follows_dollar
                    && ($firstRateDate === null || substr((string) $firstRateDate, 0, 10) > $date)) {
                    throw ValidationException::withMessages(["prices.{$index}.price_date" => [
                        "({$items[$row['item_id']]->name}) يتبع الدولار. سجّل سعر الدولار في {$date} أو قبله أولاً.",
                    ]]);
                }

                return Price::create(['price_date' => $date, 'created_by' => Auth::id()] + $row);
            });
        });
    }

    /**
     * «السعر زي ما هو»: سعر جديد بتاريخ اليوم وبالقيمة التي أكدها المورد من قبل
     */
    public function confirmUnchanged(Price $price): Price
    {
        if (! Price::query()->current()->whereKey($price->id)->exists()) {
            throw ValidationException::withMessages(['price' => ['سُجّل سعر أحدث لهذا البند. حدّث الشاشة.']]);
        }

        return $this->record([[
            'item_id'     => $price->item_id,
            'region_id'   => $price->region_id,
            'type'        => $price->type->value,
            'status'      => PriceStatus::Confirmed->value,
            'price'       => $price->price,
            'supplier_id' => $price->supplier_id,
        ]])->first();
    }

    /**
     * السعر الساري لكل بند: القديم أولاً ثم الأبعد تاريخاً
     *
     * @return array<int, array{price: Price, today: array<string, mixed>}>
     */
    public function board(?int $regionId = null): array
    {
        $prices = Price::query()
            ->current()
            ->with(['item', 'region', 'supplier'])
            ->whereHas('item', fn ($q) => $q->whereNull('deleted_at'))
            ->when($regionId !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('region_id')->orWhere('region_id', $regionId)))
            ->get();
        $today = $this->priceBook->resolveAll($prices);

        return $prices
            ->map(fn (Price $price): array => ['price' => $price, 'today' => $today[$price->id]])
            ->sortBy([
                fn (array $a, array $b): int => $b['today']['is_old'] <=> $a['today']['is_old'],
                fn (array $a, array $b): int => $b['today']['age_days'] <=> $a['today']['age_days'],
                fn (array $a, array $b): int => $a['price']->id <=> $b['price']->id,
            ])
            ->values()
            ->all();
    }

    /**
     * أسعار تنتظرها الدراسات في الولايات المفتوحة ولم تُسجَّل بعد
     *
     * @return array<int, array{study: string, region: string, region_id: int, items: array<int, string>, prices: array<int, array<string, mixed>>}>
     */
    public function missing(): array
    {
        $rows = [];
        foreach (Study::query()->with(Study::FULL)->orderBy('id')->get() as $study) {
            foreach ($this->readiness->check($study)['regions'] as $region) {
                if ($region['is_open'] && $region['missing_prices'] !== []) {
                    $rows[] = [
                        'study'     => $study->name,
                        'region'    => $region['name'],
                        'region_id' => $region['id'],
                        'items'     => $region['missing_prices'],
                        'prices'    => $this->missingPrices($study, $region['id']),
                    ];
                }
            }
        }

        return $rows;
    }

    /**
     * البنود الناقصة نفسها، حتى يُكتب سعرها في مكانها من الشاشة
     *
     * @return array<int, array{item_id: int, name: string, unit: string, type: string, type_label: string}>
     */
    protected function missingPrices(Study $study, int $regionId): array
    {
        $book = $this->priceBook->load($study->items->pluck('item_id')->all(), [$regionId])[$regionId];

        return $study->items
            ->unique(fn ($studyItem): string => PriceBook::key($studyItem->item_id, $studyItem->section->priceType()))
            ->reject(fn ($studyItem): bool => isset($book[PriceBook::key($studyItem->item_id, $studyItem->section->priceType())]))
            ->map(fn ($studyItem): array => [
                'item_id'    => $studyItem->item_id,
                'name'       => $studyItem->item->name,
                'unit'       => $studyItem->item->unit,
                'type'       => $studyItem->section->priceType()->value,
                'type_label' => $studyItem->section->priceType()->label(),
            ])
            ->values()
            ->all();
    }
}
