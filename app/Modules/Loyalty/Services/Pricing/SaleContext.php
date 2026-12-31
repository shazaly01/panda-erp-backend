<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services\Pricing;

use Carbon\CarbonInterface;

/**
 * من يشتري ومتى: ما تُحدَّد به العروض المؤهلة.
 * عند تعديل فاتورة سابقة يحمل وقت بيعها وشريحة العضو وقتها، فلا يتغير السعر المتفق عليه
 */
readonly class SaleContext
{
    public function __construct(
        public CarbonInterface $at,
        public ?int $memberId = null,
        public ?int $segmentId = null,
        public ?string $offerCode = null,
        public ?int $invoiceId = null,
    ) {}
}
