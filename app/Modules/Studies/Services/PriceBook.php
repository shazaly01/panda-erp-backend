<?php

declare(strict_types=1);

namespace App\Modules\Studies\Services;

use App\Modules\Studies\Enums\PriceStatus;
use App\Modules\Studies\Enums\PriceType;
use App\Modules\Studies\Models\DollarRate;
use App\Modules\Studies\Models\Price;
use App\Modules\Studies\Models\StudySettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * السعر الساري لكل بند في كل ولاية، بحالته وتاريخه.
 *
 * المؤكد الذي يتبع الدولار يصبح تقديرياً إذا تغير الدولار بعد يومه، ويُضرب في نسبة التغير.
 * سعر الولاية مقدم على السعر العام، إلا إذا قدُم وكان العام حديثاً.
 */
class PriceBook
{
    /**
     * @param array<int, int> $itemIds
     * @param array<int, int> $regionIds
     * @return array<int, array<string, array<string, mixed>>> ولاية ← «بند:نوع» ← السعر
     */
    public function load(array $itemIds, array $regionIds): array
    {
        $prices = Price::query()
            ->current()
            ->with('item')
            ->whereIn('item_id', array_unique($itemIds))
            ->where(fn ($q) => $q->whereNull('region_id')->orWhereIn('region_id', $regionIds))
            ->get();

        $resolved = $this->resolveAll($prices);
        $book = array_fill_keys($regionIds, []);

        foreach ($regionIds as $regionId) {
            foreach ($prices as $price) {
                if ($price->region_id !== null && $price->region_id !== $regionId) {
                    continue;
                }

                $key = self::key($price->item_id, $price->type);
                $candidate = $resolved[$price->id];
                $chosen = $book[$regionId][$key] ?? null;

                if ($chosen === null || $this->isBetter($candidate, $chosen)) {
                    $book[$regionId][$key] = $candidate;
                }
            }
        }

        return $book;
    }

    /**
     * @param Collection<int, Price> $prices
     * @return array<int, array<string, mixed>> رقم السعر ← حالته اليوم
     */
    public function resolveAll(Collection $prices): array
    {
        $rates = DollarRate::query()->orderBy('rate_date')->orderBy('id')->get(['rate', 'rate_date'])
            ->map(fn (DollarRate $rate): array => ['date' => $rate->rate_date->toDateString(), 'rate' => (float) $rate->rate])
            ->all();
        $threshold = (float) StudySettings::current()->estimate_threshold_percent;

        return $prices->keyBy('id')->map(fn (Price $price): array => $this->resolve($price, $rates, $threshold))->all();
    }

    public static function key(int $itemId, PriceType $type): string
    {
        return "{$itemId}:{$type->value}";
    }

    /**
     * @param array<int, array{date: string, rate: float}> $rates
     * @return array<string, mixed>
     */
    protected function resolve(Price $price, array $rates, float $threshold): array
    {
        $value = (float) $price->price;
        $status = $price->status;
        $date = $price->price_date->toDateString();

        if ($status === PriceStatus::Confirmed && $price->item->follows_dollar) {
            $change = $this->dollarChange($rates, $date);

            if ($change !== null && abs($change - 1) * 100 >= max($threshold, 0.01)) {
                $value = $this->roundEstimate($value * $change);
                $status = PriceStatus::Estimated;
            }
        }

        return [
            'price'        => $value,
            'status'       => $status->value,
            'status_label' => $status->label(),
            'price_date'   => $date,
            'age_days'     => (int) $price->price_date->diffInDays(Carbon::today()),
            'is_old'       => $price->price_date->diffInDays(Carbon::today()) > $price->item->valid_days,
            'is_general'   => $price->region_id === null,
        ];
    }

    /**
     * نسبة دولار اليوم إلى دولار يوم السعر، أو null إذا لا يُعرف أحدهما
     *
     * @param array<int, array{date: string, rate: float}> $rates
     */
    protected function dollarChange(array $rates, string $priceDate): ?float
    {
        $then = null;
        foreach ($rates as $rate) {
            if ($rate['date'] > $priceDate) {
                break;
            }
            $then = $rate['rate'];
        }

        $now = $rates === [] ? null : end($rates)['rate'];

        return $then !== null && $now !== null ? $now / $then : null;
    }

    /** ثلاثة أرقام معنوية، فلا يبدو التقدير أدق مما هو */
    protected function roundEstimate(float $value): float
    {
        return $value > 0 ? round($value, 2 - (int) floor(log10($value))) : 0.0;
    }

    /**
     * @param array<string, mixed> $candidate
     * @param array<string, mixed> $chosen
     */
    protected function isBetter(array $candidate, array $chosen): bool
    {
        $regional = $candidate['is_general'] ? $chosen : $candidate;
        $general = $candidate['is_general'] ? $candidate : $chosen;
        $generalWins = $regional['is_old'] && ! $general['is_old'];

        return $candidate['is_general'] === $generalWins;
    }
}
