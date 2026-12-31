<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services\Pricing;

use App\Modules\Loyalty\Models\Offer;

/**
 * أفضل تركيبة عروض للسلة، وما ينقص العميل لينال هدية
 */
readonly class PricingResult
{
    /**
     * @param list<AppliedOffer> $applied
     * @param list<array{offer: Offer, missing: float}> $suggestions الناقص من الهدية بوحدتها
     */
    public function __construct(
        public array $applied,
        public array $suggestions = [],
    ) {}

    /**
     * @return array<int, array{offer_id: int, amount: float}> رقم السطر => العرض وخصمه
     */
    public function lineDiscounts(): array
    {
        $lines = [];

        foreach ($this->applied as $applied) {
            foreach ($applied->discounts as $index => $amount) {
                $lines[$index] = ['offer_id' => $applied->offer->id, 'amount' => $amount];
            }
        }

        return $lines;
    }
}
