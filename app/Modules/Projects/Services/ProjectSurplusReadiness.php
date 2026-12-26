<?php

declare(strict_types=1);

namespace App\Modules\Projects\Services;

use App\Modules\Accounting\Contracts\SurplusReadinessCheck;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Projects\Models\Project;

/**
 * الفائض لا يُعتمد قبل خصم نصيب المشرفين من ربح كل مشروع
 */
class ProjectSurplusReadiness implements SurplusReadinessCheck
{
    public function __construct(
        protected ProjectSettlementService $settlements
    ) {}

    public function blockers(FiscalYear $year): array
    {
        if (! config('projects.enabled')) {
            return [];
        }

        return Project::query()
            ->with('costCenter')
            ->get()
            ->map(fn (Project $project): ?string => $this->settlements->pendingReason($project, $year))
            ->filter()
            ->values()
            ->all();
    }
}
