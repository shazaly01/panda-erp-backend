<?php

declare(strict_types=1);

namespace App\Modules\Projects\Services;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Services\Reporting\AccountTreeAggregator;
use App\Modules\Projects\Enums\SettlementStatus;
use App\Modules\Projects\Models\Project;

class ProjectReportService
{
    public function __construct(
        protected AccountTreeAggregator $aggregator,
        protected ProjectSettlementService $settlements
    ) {}

    /**
     * نتيجة كل المشاريع في سنة واحدة. المصروف هنا قبل نصيب المشرفين، ونصيبهم يظهر وحده.
     *
     * @return array<int, array<string, mixed>>
     */
    public function yearOverview(FiscalYear $year): array
    {
        $projects = Project::query()
            ->with([
                'costCenter',
                'settlements' => fn ($q) => $q->where('status', SettlementStatus::Approved->value)->where('fiscal_year_id', $year->id),
            ])
            ->withCount('supervisors')
            ->latest('id')
            ->get();

        $totals = $this->totalsByCostCenter($year);

        return $projects->map(function (Project $project) use ($year, $totals): array {
            $revenues = 0.0;
            $expenses = 0.0;
            foreach (CostCenter::subtreeIds($project->cost_center_id) as $centerId) {
                $revenues += $totals[$centerId]['revenues'] ?? 0.0;
                $expenses += $totals[$centerId]['expenses'] ?? 0.0;
            }

            $settlement = $project->settlements->first();
            $supervisorsAmount = $settlement ? (float) $settlement->supervisors_amount : 0.0;
            // التقريب على الصافي كما في التسوية نفسها
            $profit = (int) round(($revenues - $expenses) * 100) + (int) round($supervisorsAmount * 100);

            return [
                'id'                  => $project->id,
                'code'                => $project->costCenter->code,
                'name'                => $project->costCenter->name,
                'cost_center_id'      => $project->cost_center_id,
                'status'              => $project->status->value,
                'status_label'        => $project->status->label(),
                'funding_type_label'  => $project->funding_type->label(),
                'supervisors_percent' => (float) $project->supervisors_percent,
                'supervisors_count'   => $project->supervisors_count,
                'revenues'            => round($revenues, 2),
                'expenses'            => round($expenses - $supervisorsAmount, 2),
                'profit'              => $profit / 100,
                'settlement'          => $settlement ? [
                    'id'                   => $settlement->id,
                    'supervisors_amount'   => $supervisorsAmount,
                    'loss_carried_forward' => (float) $settlement->loss_carried_forward,
                ] : null,
                'pending_reason'      => $this->settlements->pendingReason($project, $year, $profit),
            ];
        })->all();
    }

    /**
     * إيراد ومصروف كل مركز تكلفة، باستعلام واحد لكل المشاريع
     *
     * @return array<int, array{revenues: float, expenses: float}>
     */
    protected function totalsByCostCenter(FiscalYear $year): array
    {
        $types = Account::withTrashed()->pluck('type', 'id');
        $totals = [];

        foreach ($this->aggregator->lineTotalsByCostCenter(false, $year->end_date->toDateString(), $year->start_date->toDateString()) as $row) {
            $type = $types[$row->account_id] ?? null;
            if ($row->cost_center_id === null || ! in_array($type, [AccountType::REVENUE, AccountType::EXPENSE], true)) {
                continue;
            }

            $centerId = (int) $row->cost_center_id;
            $totals[$centerId] ??= ['revenues' => 0.0, 'expenses' => 0.0];
            $net = (float) $row->total_credit - (float) $row->total_debit;

            if ($type === AccountType::REVENUE) {
                $totals[$centerId]['revenues'] += $net;
            } else {
                $totals[$centerId]['expenses'] -= $net;
            }
        }

        return $totals;
    }
}
