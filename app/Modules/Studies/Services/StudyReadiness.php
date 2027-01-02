<?php

declare(strict_types=1);

namespace App\Modules\Studies\Services;

use App\Modules\Studies\Enums\ItemSection;
use App\Modules\Studies\Enums\ScenarioType;
use App\Modules\Studies\Models\Study;

/**
 * ما ينقص الدراسة قبل نشرها، وفي أي ولاية تظهر
 */
class StudyReadiness
{
    public function __construct(
        protected PriceBook $priceBook,
        protected StudyCalculator $calculator
    ) {}

    /**
     * @return array{can_publish: bool, blockers: array<int, string>, regions: array<int, array<string, mixed>>}
     */
    public function check(Study $study): array
    {
        $study->loadMissing(Study::FULL);
        $blockers = $this->contentBlockers($study);
        $regions = $this->regions($study);

        if ($study->regions->isNotEmpty() && ! in_array(true, array_column($regions, 'is_ready'), true)) {
            $blockers[] = 'لا توجد ولاية مفتوحة اكتملت أسعارها وصحّت أرقامها.';
        }

        return ['can_publish' => $blockers === [], 'blockers' => $blockers, 'regions' => $regions];
    }

    /**
     * ما يمنع عرض أرقام هذا الحجم للناس، أو null
     *
     * @param array<string, mixed> $figures ناتج StudyCalculator
     */
    public function figuresProblem(array $figures): ?string
    {
        if ($figures['missing'] !== []) {
            return 'ينقصها سعر: ' . implode('، ', $figures['missing']);
        }

        $profits = array_column($figures['scenarios'], 'profit', 'type');
        if (count($profits) < count(ScenarioType::cases())) {
            return 'الاحتمالات الأربعة غير مكتملة.';
        }

        $ordered = array_map(fn (ScenarioType $type): float => $profits[$type->value], ScenarioType::cases());
        $sorted = $ordered;
        rsort($sorted);
        if ($ordered !== $sorted) {
            return "ترتيب الاحتمالات غير منطقي في حجم ({$figures['name']}): يجب أن يقل الربح من «كويس» إلى «كارثة».";
        }

        // دراسة أسوأ احتمالاتها رابح توهم القارئ أنه لا خسارة
        return $profits[ScenarioType::Disaster->value] >= 0
            ? "احتمال «كارثة» لا يُظهر خسارة في حجم ({$figures['name']})."
            : null;
    }

    /**
     * @return array<int, string>
     */
    protected function contentBlockers(Study $study): array
    {
        $blockers = [];
        $costs = $study->items->where('section', '!==', ItemSection::Output);

        $checks = [
            'اختر تصنيف الدراسة.'                                  => $study->category === null,
            'اكتب ملخص الدراسة.'                                   => blank($study->summary),
            'أضف صورة الدراسة.'                                    => blank($study->image_path),
            'حدد مدة الدورة بالأيام.'                              => (int) $study->cycle_days <= 0,
            'اكتب اسم المختص الذي راجع الدراسة.'                   => blank($study->reviewed_by_name),
            'اختر الولايات المناسبة.'                              => $study->regions->isEmpty(),
            'أضف حجماً واحداً على الأقل.'                          => $study->sizes->isEmpty(),
            'أضف بنود التشغيل.'                                    => $study->items->where('section', ItemSection::Running)->isEmpty(),
            'أضف ما يُنتج ويُباع.'                                 => $study->items->where('section', ItemSection::Output)->isEmpty(),
            'أكمل الاحتمالات الأربعة.'                             => $study->scenarios->count() < count(ScenarioType::cases()),
            'أضف خطراً واحداً على الأقل وكيف يتفاداه.'             => $study->risks->isEmpty(),
            'أضف خطوات الخطة.'                                     => $study->steps->isEmpty(),
            'اربط كل بند تكلفة بخطوة في الخطة حتى تكتمل ميزانيتها.' => $study->steps->isNotEmpty() && $costs->contains(fn ($item): bool => $item->step_id === null),
        ];
        foreach ($checks as $message => $fails) {
            if ($fails) {
                $blockers[] = $message;
            }
        }

        foreach ($study->sizes as $size) {
            $empty = $study->items->filter(fn ($item): bool => $item->quantityFor($size->id) === null);
            if ($empty->isNotEmpty()) {
                $blockers[] = "اكتب الكميات الناقصة في حجم ({$size->name}): " . $empty->map(fn ($item): string => $item->item->name)->unique()->implode('، ');
            }
        }

        return $blockers;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function regions(Study $study): array
    {
        $book = $this->priceBook->load($study->items->pluck('item_id')->all(), $study->regions->pluck('id')->all());

        return $study->regions->map(function ($region) use ($study, $book): array {
            $problems = [];
            $missing = [];
            foreach ($study->sizes as $size) {
                $figures = $this->calculator->calculate($study, $size, $book[$region->id]);
                $missing = [...$missing, ...$figures['missing']];
                $problem = $this->figuresProblem($figures);
                if ($problem !== null) {
                    $problems[] = $problem;
                }
            }

            return [
                'id'             => $region->id,
                'name'           => $region->name,
                'is_open'        => $region->is_active,
                'is_ready'       => $region->is_active && $study->sizes->isNotEmpty() && $problems === [],
                'missing_prices' => array_values(array_unique($missing)),
                'problems'       => array_values(array_unique($problems)),
            ];
        })->all();
    }
}
