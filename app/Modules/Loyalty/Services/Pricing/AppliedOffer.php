<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services\Pricing;

use App\Modules\Loyalty\Models\Offer;

/**
 * عرض انطبق على السلة: كم مرة، وخصم كل سطر، والسطور التي شاركت فيه
 */
readonly class AppliedOffer
{
    /**
     * @param array<int, float> $discounts رقم السطر => الخصم
     * @param list<int> $lines كل سطر دخل في العرض ولو لم يُخصم منه
     */
    public function __construct(
        public Offer $offer,
        public int $times,
        public array $discounts,
        public array $lines,
    ) {}

    public function saving(): float
    {
        return round(array_sum($this->discounts), 2);
    }
}
