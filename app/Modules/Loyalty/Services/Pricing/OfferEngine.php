<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services\Pricing;

use App\Modules\Loyalty\Enums\DiscountType;
use App\Modules\Loyalty\Enums\OfferItemRole;
use App\Modules\Loyalty\Enums\OfferType;
use App\Modules\Loyalty\Models\Offer;
use App\Modules\Loyalty\Models\OfferItem;

/**
 * حساب بحت بلا قراءة ولا كتابة: يختار للعميل أوفر تركيبة من العروض المؤهلة.
 *
 * القاعدة: السطر لا يأخذ أكثر من عرض، والسطور التي دخلت في هدية لا يدخلها عرض آخر.
 * نجرّب كل مجموعات الهدايا التي لا تتقاطع، وما بقي من السطور يأخذ أفضل عرض سعر له، ثم نختار الأوفر.
 */
class OfferEngine
{
    private const EPSILON = 0.000001;

    /** حد لعدد الهدايا المؤهلة معاً، فلا يبطؤ الكاشير مهما كثرت العروض (2^12 تركيبة) */
    private const MAX_GIFT_OFFERS = 12;

    /**
     * @param array<int, CartLine> $lines
     * @param iterable<Offer> $offers عروض مؤهلة لهذا العميل الآن
     */
    public function price(array $lines, iterable $offers): PricingResult
    {
        $gifts = [];
        $suggestions = [];
        $priceOptions = [];

        foreach ($offers as $offer) {
            if ($offer->type === OfferType::Price) {
                foreach ($this->priceDiscounts($offer, $lines) as $index => $amount) {
                    if ($amount > ($priceOptions[$index]['amount'] ?? 0)) {
                        $priceOptions[$index] = ['offer' => $offer, 'amount' => $amount];
                    }
                }

                continue;
            }

            $gift = $this->gift($offer, $lines);

            if ($gift !== null) {
                $gifts[] = $gift;
            }

            $missing = $this->missingGift($offer, $lines, $gift?->times ?? 0);

            if ($missing !== null) {
                $suggestions[] = ['offer' => $offer, 'missing' => $missing, 'lines' => $this->touched($offer, $lines)];
            }
        }

        $chosen = $this->bestGifts($gifts, $priceOptions);
        $taken = array_merge([], ...array_map(fn (AppliedOffer $gift): array => $gift->lines, $chosen));

        return new PricingResult(
            [...$chosen, ...$this->groupPriceOffers(array_diff_key($priceOptions, array_flip($taken)))],
            $this->relevantSuggestions($suggestions, $chosen),
        );
    }

    /**
     * أثر عرض هدية واحد على السلة، أو null إن لم يتحقق شرطه مرة واحدة على الأقل
     *
     * @param array<int, CartLine> $lines
     */
    public function gift(Offer $offer, array $lines): ?AppliedOffer
    {
        $lines = array_intersect_key($lines, array_flip($this->touched($offer, $lines)));
        $setSize = $this->setSize($offer);

        if ($lines === [] || $setSize <= 0) {
            return null;
        }

        $limit = (int) floor(array_sum(array_map(fn (CartLine $line): float => $line->baseQuantity, $lines)) / $setSize + self::EPSILON);
        $limit = $offer->max_per_invoice !== null ? min($limit, $offer->max_per_invoice) : $limit;
        $times = 0;

        // أكبر عدد مرات ممكن: ما يصلح لعدد يصلح لما دونه
        while ($times < $limit) {
            $middle = intdiv($times + $limit + 1, 2);

            if ($this->allocate($offer, $lines, $middle, $middle) !== null) {
                $times = $middle;
            } else {
                $limit = $middle - 1;
            }
        }

        if ($times === 0) {
            return null;
        }

        $discounts = [];
        foreach ($this->allocate($offer, $lines, $times, $times)['gift'] as $index => $quantity) {
            $line = $lines[$index];
            $amount = min($line->gross, round($line->gross * $quantity / $line->baseQuantity, 2));

            if ($amount > 0) {
                $discounts[$index] = $amount;
            }
        }

        return $discounts === [] ? null : new AppliedOffer($offer, $times, $discounts, array_keys($lines));
    }

    /**
     * السطور التي يعنيها العرض
     *
     * @param array<int, CartLine> $lines
     * @return list<int>
     */
    public function touched(Offer $offer, array $lines): array
    {
        return array_keys(array_filter(
            $lines,
            fn (CartLine $line): bool => $offer->items->contains(fn (OfferItem $item): bool => $this->matches($item, $line))
        ));
    }

    public function matches(OfferItem $item, CartLine $line): bool
    {
        return match (true) {
            $line->baseQuantity <= 0    => false,
            $item->product_id !== null  => $item->product_id === $line->productId
                && ($item->product_unit_id === null || $item->product_unit_id === $line->productUnitId),
            $item->category_id !== null => in_array($item->category_id, $line->categoryPath, true),
            default                     => true,
        };
    }

    /**
     * خصم عرض السعر على كل سطر يشمله
     *
     * @param array<int, CartLine> $lines
     * @return array<int, float>
     */
    protected function priceDiscounts(Offer $offer, array $lines): array
    {
        $discounts = [];

        foreach ($lines as $index => $line) {
            foreach ($offer->itemsWithRole(OfferItemRole::Target) as $item) {
                if (! $this->matches($item, $line)) {
                    continue;
                }

                // القيمة للوحدة المحددة في العرض، وللوحدة الأساسية إن لم تُحدد، فلا يُباع الكرتون بسعر الحبة
                $units = $line->baseQuantity / $item->factor();
                $value = (float) $offer->discount_value;

                $amount = match ($offer->discount_type) {
                    DiscountType::Percentage => $line->gross * $value / 100,
                    DiscountType::Amount     => $value * $units,
                    DiscountType::FixedPrice => $line->gross - $value * $units,
                    default                  => 0.0,
                };
                $amount = min($line->gross, round($amount, 2));

                if ($amount > ($discounts[$index] ?? 0)) {
                    $discounts[$index] = $amount;
                }
            }
        }

        return $discounts;
    }

    /**
     * توزيع كميات العرض على السطور من الأضيق (صنف بوحدته) إلى الأوسع (أي صنف)، فلا يأخذ الشرط الواسع
     * ما لا يقوم الضيق إلا به. الهدية تأخذ الأرخص، والمشترى يترك أصناف الهدية لها ما أمكن
     *
     * @param array<int, CartLine> $lines
     * @return array{gift: array<int, float>, left: array<int, float>}|null كمية الهدية من كل سطر وما بقي منه، أو null إن لم تكفِ السلة
     */
    protected function allocate(Offer $offer, array $lines, int $buyTimes, int $giftTimes): ?array
    {
        $available = array_map(fn (CartLine $line): float => $line->baseQuantity, $lines);
        $giftItems = $offer->itemsWithRole(OfferItemRole::Gift);
        $isGiftLine = fn (int $index): bool => $giftItems->contains(fn (OfferItem $gift): bool => $this->matches($gift, $lines[$index]));

        $demands = [];
        foreach ($offer->items as $item) {
            $isGift = $item->role === OfferItemRole::Gift;
            $matching = array_filter($lines, fn (CartLine $line): bool => $this->matches($item, $line));

            $demands[] = [
                'gift'        => $isGift,
                'needed'      => $item->baseQuantity() * ($isGift ? $giftTimes : $buyTimes),
                'lines'       => $matching,
                'specificity' => $this->specificity($item, $matching),
            ];
        }

        usort($demands, fn (array $a, array $b): int => [$b['specificity'], $b['gift']] <=> [$a['specificity'], $a['gift']]);

        $given = [];
        foreach ($demands as $demand) {
            $order = array_keys($demand['lines']);
            usort($order, fn (int $a, int $b): int => $demand['gift']
                ? [$lines[$a]->basePrice(), $a] <=> [$lines[$b]->basePrice(), $b]
                : [$isGiftLine($a), $a] <=> [$isGiftLine($b), $b]);

            $needed = $demand['needed'];
            foreach ($order as $index) {
                $taken = min($needed, $available[$index]);

                if ($taken <= self::EPSILON) {
                    continue;
                }

                $available[$index] -= $taken;
                $needed -= $taken;

                if ($demand['gift']) {
                    $given[$index] = ($given[$index] ?? 0.0) + $taken;
                }
            }

            if ($needed > self::EPSILON) {
                return null;
            }
        }

        return ['gift' => $given, 'left' => $available];
    }

    /**
     * العميل اشترى ما يستحق به هدية إضافية وليست في سلته: كم ينقصه منها، بوحدة الهدية
     *
     * @param array<int, CartLine> $lines
     */
    protected function missingGift(Offer $offer, array $lines, int $times): ?float
    {
        $gift = $offer->itemsWithRole(OfferItemRole::Gift)->first();
        $next = $times + 1;

        if ($gift === null || ($offer->max_per_invoice !== null && $next > $offer->max_per_invoice)) {
            return null;
        }

        $lines = array_intersect_key($lines, array_flip($this->touched($offer, $lines)));

        if ($lines === [] || $this->allocate($offer, $lines, $next, $times) === null) {
            return null;
        }

        // نضيف من الهدية سطراً وهمياً هو آخر ما يُؤخذ منه، فما أُخذ منه هو الناقص
        $enough = $this->setSize($offer) * $next;
        $inCart = array_filter($lines, fn (CartLine $line): bool => $line->productId === $gift->product_id);
        $lines[PHP_INT_MAX] = new CartLine(
            index: PHP_INT_MAX,
            productId: (int) $gift->product_id,
            productUnitId: $gift->product_unit_id,
            categoryPath: $inCart !== [] ? reset($inCart)->categoryPath : [],
            baseQuantity: $enough,
            gross: INF,
        );
        $allocation = $this->allocate($offer, $lines, $next, $next);
        $missing = $allocation !== null ? $enough - $allocation['left'][PHP_INT_MAX] : 0.0;

        return $missing > self::EPSILON ? round($missing / $gift->factor(), 4) : null;
    }

    /**
     * كمية المجموعة الواحدة (المشترى والهدية) بالوحدة الأساسية
     */
    protected function setSize(Offer $offer): float
    {
        return $offer->items->sum(fn (OfferItem $item): float => $item->baseQuantity());
    }

    /**
     * @param array<int, CartLine> $matching
     */
    protected function specificity(OfferItem $item, array $matching): int
    {
        return match (true) {
            $item->product_unit_id !== null => PHP_INT_MAX,
            $item->product_id !== null      => PHP_INT_MAX - 1,
            $item->category_id !== null     => $matching === []
                ? 1
                : 1 + (int) array_search($item->category_id, reset($matching)->categoryPath, true),
            default                         => 0,
        };
    }

    /**
     * أوفر مجموعة هدايا لا يتقاطع سطر منها مع أخرى، محسوباً معها أفضل سعر لبقية السطور
     *
     * @param list<AppliedOffer> $gifts
     * @param array<int, array{offer: Offer, amount: float}> $priceOptions
     * @return list<AppliedOffer>
     */
    protected function bestGifts(array $gifts, array $priceOptions): array
    {
        usort($gifts, fn (AppliedOffer $a, AppliedOffer $b): int => [$b->saving(), $a->offer->id] <=> [$a->saving(), $b->offer->id]);
        $gifts = array_slice($gifts, 0, self::MAX_GIFT_OFFERS);

        // مكسب الهدية الحقيقي ما تزيده على خصم السعر الذي كانت سطورها ستأخذه بدونها
        $gains = array_map(
            fn (AppliedOffer $gift): float => $gift->saving() - array_sum(array_column(array_intersect_key($priceOptions, array_flip($gift->lines)), 'amount')),
            $gifts
        );

        $best = ['gain' => 0.0, 'gifts' => []];
        $search = function (int $position, float $gain, array $chosen, array $taken) use (&$search, &$best, $gifts, $gains): void {
            if ($gain > $best['gain'] + self::EPSILON) {
                $best = ['gain' => $gain, 'gifts' => $chosen];
            }

            for ($i = $position, $count = count($gifts); $i < $count; $i++) {
                if (array_intersect($gifts[$i]->lines, $taken) === []) {
                    $search($i + 1, $gain + $gains[$i], [...$chosen, $gifts[$i]], [...$taken, ...$gifts[$i]->lines]);
                }
            }
        };
        $search(0, 0.0, [], []);

        return $best['gifts'];
    }

    /**
     * @param array<int, array{offer: Offer, amount: float}> $options
     * @return list<AppliedOffer>
     */
    protected function groupPriceOffers(array $options): array
    {
        $grouped = [];

        foreach ($options as $index => $option) {
            $grouped[$option['offer']->id]['offer'] = $option['offer'];
            $grouped[$option['offer']->id]['discounts'][$index] = $option['amount'];
        }

        return array_values(array_map(
            fn (array $group): AppliedOffer => new AppliedOffer($group['offer'], 1, $group['discounts'], array_keys($group['discounts'])),
            $grouped
        ));
    }

    /**
     * لا نقترح هدية تخص سطوراً أخذت عرضاً آخر أوفر للعميل
     *
     * @param list<array{offer: Offer, missing: float, lines: list<int>}> $suggestions
     * @param list<AppliedOffer> $chosen
     * @return list<array{offer: Offer, missing: float}>
     */
    protected function relevantSuggestions(array $suggestions, array $chosen): array
    {
        $relevant = array_filter($suggestions, fn (array $suggestion): bool => array_filter(
            $chosen,
            fn (AppliedOffer $gift): bool => $gift->offer->id !== $suggestion['offer']->id && array_intersect($gift->lines, $suggestion['lines']) !== []
        ) === []);

        return array_values(array_map(fn (array $s): array => ['offer' => $s['offer'], 'missing' => $s['missing']], $relevant));
    }
}
