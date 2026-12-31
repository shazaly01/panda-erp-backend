<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services\Pricing;

use App\Modules\Loyalty\Models\Offer;

/**
 * وضع العروض على بنود الفاتورة. مرجع واحد لمعاينة الكاشير ولحفظ الفاتورة، فلا يختلف ما رآه عمّا حُفظ
 */
class SalePricingService
{
    public function __construct(
        protected CartReader $reader,
        protected OfferEligibility $eligibility,
        protected OfferEngine $engine
    ) {}

    /**
     * البنود بأسعارها الأصلية: يُرفع خصم العروض السابق ويبقى الخصم اليدوي
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    public function withoutOffers(array $items): array
    {
        return array_map(function (array $item): array {
            if (! empty($item['loyalty_offer_id'])) {
                $item['discount_type'] = 'fixed';
                $item['discount_value'] = 0;
            }
            $item['loyalty_offer_id'] = null;

            return $item;
        }, $items);
    }

    /**
     * نتيجة التسعير لفاتورة بيعت خارج الولاء: أسعارها الأصلية بلا عروض
     *
     * @param array<int, array<string, mixed>> $items
     * @return array{items: array<int, array<string, mixed>>, result: PricingResult, offers: array<int, Offer>, excluded: list<array{offer: Offer, reason: string}>}
     */
    public function untouched(array $items): array
    {
        return ['items' => $this->withoutOffers($items), 'result' => new PricingResult([]), 'offers' => [], 'excluded' => []];
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @param bool $lock عند الحفظ: يقفل العروض المحدودة العدد
     * @return array{items: array<int, array<string, mixed>>, result: PricingResult, offers: array<int, Offer>, excluded: list<array{offer: Offer, reason: string}>}
     */
    public function apply(array $items, SaleContext $context, bool $lock = false): array
    {
        $items = $this->withoutOffers($items);
        $lines = $this->reader->read(array_filter($items, fn (array $item): bool => InvoiceMath::discount($item) <= 0));

        $eligible = [];
        $excluded = [];
        $running = $lines !== [] || $context->offerCode !== null ? $this->eligibility->running($context) : [];

        foreach ($running as $offer) {
            if ($this->engine->touched($offer, $lines) === []) {
                continue;
            }

            $reason = $this->eligibility->rejectionReason($offer, $context, $lock);

            if ($reason === null) {
                $eligible[] = $offer;
            } else {
                $excluded[] = ['offer' => $offer, 'reason' => $reason];
            }
        }

        $result = $this->engine->price($lines, $eligible);

        foreach ($result->lineDiscounts() as $index => $discount) {
            $items[$index]['discount_type'] = 'fixed';
            $items[$index]['discount_value'] = $discount['amount'];
            $items[$index]['loyalty_offer_id'] = $discount['offer_id'];
        }

        return ['items' => $items, 'result' => $result, 'offers' => collect($running)->keyBy('id')->all(), 'excluded' => $excluded];
    }

    /**
     * كم مرة تحقق العرض في فاتورة محفوظة، وأي بنودها دخلت فيه
     *
     * @param array<int, array<string, mixed>> $items بنود بلا خصم يدوي وبلا بنود العروض الأخرى
     * @return array{times: int, lines: list<int>}
     */
    public function usage(Offer $offer, array $items): array
    {
        $applied = $this->engine->gift($offer, $this->reader->read($items));

        return ['times' => $applied?->times ?? 1, 'lines' => $applied?->lines ?? []];
    }
}
