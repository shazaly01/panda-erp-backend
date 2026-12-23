<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Contracts\PartySearchProviderInterface;
use App\Modules\Accounting\DTO\PartySearchResult;
use App\Modules\Accounting\Services\SearchProviders\AccountSearchProvider;
use App\Modules\Accounting\Services\SearchProviders\WarehouseSearchProvider;
use App\Modules\Accounting\Services\SearchProviders\EmployeeSearchProvider;
use App\Modules\Accounting\Services\SearchProviders\PartnerSearchProvider;

class AccountPartySearchService
{
    /**
     * الحد الأقصى لإجمالي النتائج المعروضة بعد الدمج والترتيب
     */
    private const MAX_TOTAL_RESULTS = 30;

    /**
     * @var array<string, PartySearchProviderInterface>
     */
    protected array $providers = [];

    public function __construct(
        AccountSearchProvider $accountProvider,
        WarehouseSearchProvider $warehouseProvider,
        EmployeeSearchProvider $employeeProvider,
        PartnerSearchProvider $partnerProvider
    ) {
        $this->registerProvider($accountProvider);
        $this->registerProvider($warehouseProvider);
        $this->registerProvider($employeeProvider);
        $this->registerProvider($partnerProvider);
    }

    /**
     * تسجيل مزوّد بحث جديد ديناميكياً
     */
    public function registerProvider(PartySearchProviderInterface $provider): void
    {
        $this->providers[$provider->getKey()] = $provider;
    }

    /**
     * استعلام البحث الموحد عبر كافة المزودات المحددة، مرتباً حسب درجة التطابق وسياق الشاشة
     *
     * @param string $query نص البحث
     * @param array<int, string> $allowedTypes الأنواع المسموح بالبحث فيها (فارغ = الكل)
     * @param int $limitPerType الحد الأقصى للنتائج لكل مزود
     * @param string $context سياق الشاشة (receipt / payment / journal / statement / any)
     * @return array<int, array<string, mixed>>
     */
    public function search(
        string $query,
        array $allowedTypes = [],
        int $limitPerType = 10,
        string $context = PartySearchProviderInterface::CONTEXT_ANY
    ): array {
        $trimmedQuery = trim($query);

        if ($trimmedQuery === '') {
            return [];
        }

        $limitPerType = max(1, min($limitPerType, 25));

        /** @var array<int, PartySearchResult> $results */
        $results = [];

        foreach ($this->providers as $key => $provider) {
            if (!empty($allowedTypes) && !in_array($key, $allowedTypes, true)) {
                continue;
            }

            array_push($results, ...$provider->search($trimmedQuery, $limitPerType, $context));
        }

        // ترتيب مستقر: الأعلى تطابقاً أولاً، ثم النتائج المتاحة قبل المعطلة، مع الحفاظ على ترتيب المزود عند التساوي
        $indexed = array_map(null, array_keys($results), $results);
        usort($indexed, function (array $a, array $b): int {
            [$indexA, $resultA] = $a;
            [$indexB, $resultB] = $b;

            return [$resultA->disabled, -$resultA->score, $indexA] <=> [$resultB->disabled, -$resultB->score, $indexB];
        });

        return array_map(
            fn (array $pair): array => $pair[1]->toArray(),
            array_slice($indexed, 0, self::MAX_TOTAL_RESULTS)
        );
    }

    /**
     * استرجاع قائمة بجميع المفاتيح والأسماء المسجلة للمزودات
     *
     * @return array<int, array<string, string>>
     */
    public function getAvailableTypes(): array
    {
        $types = [];

        foreach ($this->providers as $provider) {
            $types[] = [
                'key'   => $provider->getKey(),
                'label' => $provider->getLabel(),
            ];
        }

        return $types;
    }
}
