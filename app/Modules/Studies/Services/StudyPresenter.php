<?php

declare(strict_types=1);

namespace App\Modules\Studies\Services;

use App\Modules\Studies\Enums\ItemSection;
use App\Modules\Studies\Enums\StudyStatus;
use App\Modules\Studies\Models\Region;
use App\Modules\Studies\Models\Study;
use App\Modules\Studies\Models\StudySettings;
use App\Modules\Studies\Models\StudySize;
use Illuminate\Support\Collection;

/**
 * الدراسة كما يراها مستخدم التطبيق: كل الأحجام والاحتمالات محسوبة جاهزة، فيبدّل بينها دون إنترنت.
 * لا يخرج منها مورد ولا مشروع ولا مساهم.
 */
class StudyPresenter
{
    public function __construct(
        protected PriceBook $priceBook,
        protected StudyCalculator $calculator,
        protected StudyReadiness $readiness,
        protected StudyShareText $shareText
    ) {}

    /**
     * المنشور المكتمل في الولاية أولاً، ثم «قريباً»
     *
     * @return array<int, array<string, mixed>>
     */
    public function cards(Region $region): array
    {
        $studies = Study::query()
            ->with(Study::FULL)
            ->whereIn('status', [StudyStatus::Published, StudyStatus::ComingSoon])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $published = $studies->where('status', StudyStatus::Published)->filter(fn (Study $study): bool => $study->regions->contains('id', $region->id));
        $prices = $this->priceBook->load($published->flatMap(fn (Study $study) => $study->items->pluck('item_id'))->all(), [$region->id])[$region->id];

        $cards = [];
        foreach ($published as $study) {
            $sizes = $this->sizes($study, $prices);
            if ($sizes !== null) {
                $cards[] = $this->heading($study) + ['sizes' => array_map(fn (array $size): array => array_intersect_key($size, array_flip([
                    'id', 'name', 'capital', 'profit', 'monthly_profit', 'max_loss', 'payback_days', 'price_quality',
                ])), $sizes)];
            }
        }
        foreach ($studies->where('status', StudyStatus::ComingSoon) as $study) {
            $cards[] = $this->heading($study) + ['sizes' => []];
        }

        return $cards;
    }

    /**
     * الدراسة كاملة، أو null إذا لم تكتمل أرقامها في هذه الولاية
     *
     * @return array<string, mixed>|null
     */
    public function detail(Study $study, Region $region): ?array
    {
        $study->loadMissing(Study::FULL);
        $prices = $this->priceBook->load($study->items->pluck('item_id')->all(), [$region->id])[$region->id];
        $sizes = $this->sizes($study, $prices);

        if ($sizes === null) {
            return null;
        }

        $settings = StudySettings::current();
        $detail = $this->heading($study) + [
            'description'       => $study->description,
            'region'            => ['id' => $region->id, 'name' => $region->name],
            'setup_days'        => $study->setup_days,
            'reserve_percent'   => (float) $study->reserve_percent,
            'reviewed_by'       => $study->reviewed_by_name,
            'reviewed_at'       => $study->reviewed_at?->toDateString(),
            'prices_as_of'      => today()->toDateString(),
            'risks'             => $study->risks->map(fn ($risk): array => $risk->only(['title', 'impact', 'prevention']))->values()->all(),
            'steps'             => $study->steps->map(fn ($step): array => [
                'title'         => $step->title,
                'details'       => $step->details,
                'phase'         => $step->phase->value,
                'phase_label'   => $step->phase->label(),
                'start_day'     => $step->start_day,
                'duration_days' => $step->duration_days,
            ])->values()->all(),
            'disclaimer'        => $settings->disclaimer,
            'commission_notice' => $settings->commission_notice,
        ];

        $detail['sizes'] = array_map(fn (array $size): array => $size + [
            'share_text' => $this->shareText->build($detail, $size, $settings->app_url),
        ], $sizes);

        return $detail;
    }

    /**
     * أرقام كل الأحجام، أو null إذا كان أحدها لا يصلح للعرض
     *
     * @param array<string, array<string, mixed>> $prices
     * @return array<int, array<string, mixed>>|null
     */
    protected function sizes(Study $study, array $prices): ?array
    {
        $sizes = [];
        foreach ($study->sizes as $size) {
            $figures = $this->calculator->calculate($study, $size, $prices);
            if ($this->readiness->figuresProblem($figures) !== null) {
                return null;
            }

            $sizes[] = $this->withBreakEvenPrice(array_diff_key($figures, ['missing' => 1]));
        }

        return $sizes === [] ? null : $sizes;
    }

    /**
     * سعر التعادل رقماً إذا كان المنتج واحداً، ومع أكثر من منتج تكفي نسبة الانخفاض
     *
     * @param array<string, mixed> $figures
     * @return array<string, mixed>
     */
    protected function withBreakEvenPrice(array $figures): array
    {
        if ($figures['break_even'] === null) {
            return $figures;
        }

        $outputs = array_values(array_filter($figures['lines'], fn (array $line): bool => $line['section'] === ItemSection::Output->value));
        $ratio = $figures['break_even']['ratio'];
        unset($figures['break_even']['ratio']);
        $figures['break_even'] += count($outputs) === 1
            ? ['item' => $outputs[0]['name'], 'unit' => $outputs[0]['unit'], 'price' => round($outputs[0]['price'] * $ratio, 2)]
            : ['item' => null, 'unit' => null, 'price' => null];

        return $figures;
    }

    /**
     * @return array<string, mixed>
     */
    protected function heading(Study $study): array
    {
        return [
            'id'           => $study->id,
            'name'         => $study->name,
            'category'     => $study->category?->value,
            'summary'      => $study->summary,
            'image_url'    => $study->imageUrl(),
            'status'       => $study->status->value,
            'status_label' => $study->status->label(),
            'cycle_name'   => $study->cycle_name,
            'cycle_days'   => $study->cycle_days,
        ];
    }
}
