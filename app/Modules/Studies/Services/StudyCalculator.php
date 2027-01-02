<?php

declare(strict_types=1);

namespace App\Modules\Studies\Services;

use App\Modules\Studies\Enums\ItemSection;
use App\Modules\Studies\Enums\PriceStatus;
use App\Modules\Studies\Enums\ScenarioType;
use App\Modules\Studies\Models\Study;
use App\Modules\Studies\Models\StudyScenario;
use App\Modules\Studies\Models\StudySize;

/**
 * أرقام حجم واحد من دراسة بأسعار ولاية واحدة. طريقة واحدة لكل الدراسات حتى تصح المقارنة بينها.
 *
 * المطلوب = التأسيس + ما يُدفع من التشغيل قبل أول بيع + الاحتياطي.
 * ربح الدورة = البيع بعد الفاقد − التشغيل. والتأسيس يُسترد من أرباح الدورات.
 */
class StudyCalculator
{
    private const DAYS_IN_MONTH = 30;

    /**
     * @param Study $study محمّلة بـ Study::FULL
     * @param array<string, array<string, mixed>> $prices أسعار الولاية من PriceBook
     * @return array<string, mixed>
     */
    public function calculate(Study $study, StudySize $size, array $prices): array
    {
        $totals = ['setup' => 0.0, 'running' => 0.0, 'output' => 0.0];
        $upfront = 0.0;
        $lines = [];
        $missing = [];
        $stepIndexes = $study->steps->pluck('id')->flip();
        $stepBudgets = array_fill(0, $study->steps->count(), 0.0);

        foreach ($study->items as $studyItem) {
            $section = $studyItem->section;
            $quantity = $studyItem->quantityFor($size->id) ?? 0.0;
            $price = $prices[PriceBook::key($studyItem->item_id, $section->priceType())] ?? null;

            if ($price === null) {
                $missing[] = $studyItem->item->name . ' (' . $section->priceType()->label() . ')';

                continue;
            }
            if ($quantity <= 0) {
                continue;
            }

            $total = round($quantity * $price['price'], 2);
            $totals[$section->value] += $total;
            if ($section === ItemSection::Running) {
                $upfront += $total * (float) $studyItem->upfront_percent / 100;
            }

            $step = $studyItem->step_id !== null ? $stepIndexes->get($studyItem->step_id) : null;
            if ($step !== null && $section !== ItemSection::Output) {
                $stepBudgets[$step] += $total;
            }

            $lines[] = [
                'name'     => $studyItem->item->name,
                'unit'     => $studyItem->item->unit,
                'section'  => $section->value,
                'step'     => $step,
                'note'     => $studyItem->note,
                'quantity' => $quantity,
                'total'    => $total,
            ] + $price;
        }

        $result = ['id' => $size->id, 'name' => $size->name, 'missing' => array_values(array_unique($missing)), 'lines' => $lines];

        return $missing !== [] ? $result : $result + $this->figures($study, $totals, $upfront) + [
            'step_budgets'  => array_map(fn (float $budget): float => round($budget, 2), $stepBudgets),
            'price_quality' => $this->priceQuality($lines),
        ];
    }

    /**
     * @param array{setup: float, running: float, output: float} $totals
     * @return array<string, mixed>
     */
    protected function figures(Study $study, array $totals, float $upfront): array
    {
        $reserve = round(($totals['setup'] + $upfront) * (float) $study->reserve_percent / 100, 2);
        $scenarios = [];
        foreach ($study->scenarios as $scenario) {
            $scenarios[$scenario->type->value] = $this->scenario($scenario, $totals);
        }

        $expected = $scenarios[ScenarioType::Expected->value] ?? null;
        $disaster = $scenarios[ScenarioType::Disaster->value] ?? null;
        $cycleDays = (int) $study->cycle_days;
        $isComputable = $expected !== null && $cycleDays > 0;

        return [
            'setup_cost'     => round($totals['setup'], 2),
            'running_cost'   => round($totals['running'], 2),
            'reserve'        => $reserve,
            'capital'        => round($totals['setup'] + $upfront + $reserve, 2),
            'profit'         => $expected['profit'] ?? null,
            'monthly_profit' => $isComputable ? round($expected['profit'] / $cycleDays * self::DAYS_IN_MONTH, 2) : null,
            'max_loss'       => $disaster !== null ? max(0.0, -$disaster['profit']) : null,
            'payback_days'   => $isComputable ? $this->paybackDays($study, $totals['setup'], $expected['profit']) : null,
            'break_even'     => $expected !== null ? $this->breakEven($study, $expected) : null,
            'scenarios'      => array_values(array_filter(array_map(
                fn (ScenarioType $type): ?array => $scenarios[$type->value] ?? null,
                ScenarioType::cases()
            ))),
        ];
    }

    /**
     * @param array{setup: float, running: float, output: float} $totals
     * @return array<string, mixed>
     */
    protected function scenario(StudyScenario $scenario, array $totals): array
    {
        $revenue = round($totals['output'] * (1 - (float) $scenario->output_loss_percent / 100) * (1 + (float) $scenario->sale_price_percent / 100), 2);
        $cost = round($totals['running'] * (1 + (float) $scenario->cost_percent / 100), 2);

        return [
            'type'                => $scenario->type->value,
            'label'               => $scenario->type->label(),
            'note'                => $scenario->note,
            'output_loss_percent' => (float) $scenario->output_loss_percent,
            'sale_price_percent'  => (float) $scenario->sale_price_percent,
            'cost_percent'        => (float) $scenario->cost_percent,
            'revenue'             => $revenue,
            'cost'                => $cost,
            'profit'              => round($revenue - $cost, 2),
        ];
    }

    /** أيام التجهيز ثم الدورات التي يغطي ربحها التأسيس، أو null إذا لا ربح */
    protected function paybackDays(Study $study, float $setup, float $profit): ?int
    {
        if ($profit <= 0) {
            return null;
        }

        return $study->setup_days + max(1, (int) ceil(round($setup / $profit, 6))) * $study->cycle_days;
    }

    /**
     * كم ينخفض سعر البيع قبل أن تبدأ الخسارة
     *
     * @param array<string, mixed> $expected
     * @return array<string, mixed>|null
     */
    protected function breakEven(Study $study, array $expected): ?array
    {
        if ($expected['revenue'] <= 0) {
            return null;
        }

        return [
            'ratio'                   => $expected['cost'] / $expected['revenue'],
            'sale_price_drop_percent' => round((1 - $expected['cost'] / $expected['revenue']) * 100, 1),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     * @return array<string, mixed>
     */
    protected function priceQuality(array $lines): array
    {
        $statuses = array_count_values(array_column($lines, 'status'));
        $dates = array_column($lines, 'price_date');

        return [
            'confirmed'   => $statuses[PriceStatus::Confirmed->value] ?? 0,
            'estimated'   => $statuses[PriceStatus::Estimated->value] ?? 0,
            'trial'       => $statuses[PriceStatus::Trial->value] ?? 0,
            'old'         => count(array_filter(array_column($lines, 'is_old'))),
            'oldest_date' => $dates === [] ? null : min($dates),
            'newest_date' => $dates === [] ? null : max($dates),
        ];
    }
}
