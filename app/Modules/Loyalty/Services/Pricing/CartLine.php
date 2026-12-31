<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services\Pricing;

/**
 * سطر سلة جاهز لحساب العروض: كميته بالوحدة الأساسية ومسار تصنيفه
 */
readonly class CartLine
{
    /**
     * @param list<int> $categoryPath من التصنيف الأعلى إلى تصنيف الصنف
     */
    public function __construct(
        public int $index,
        public int $productId,
        public ?int $productUnitId,
        public array $categoryPath,
        public float $baseQuantity,
        public float $gross,
    ) {}

    public function basePrice(): float
    {
        return $this->baseQuantity > 0 ? $this->gross / $this->baseQuantity : 0.0;
    }
}
