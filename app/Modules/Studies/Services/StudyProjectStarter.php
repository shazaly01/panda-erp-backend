<?php

declare(strict_types=1);

namespace App\Modules\Studies\Services;

use App\Modules\Accounting\Enums\BudgetControlMode;
use App\Modules\Accounting\Enums\BudgetPeriodType;
use App\Modules\Accounting\Services\BudgetService;
use App\Modules\Projects\Enums\FundingType;
use App\Modules\Projects\Enums\ProjectStatus;
use App\Modules\Projects\Services\ProjectService;
use App\Modules\Studies\Models\Region;
use App\Modules\Studies\Models\Study;
use App\Modules\Studies\Models\StudyProjectLink;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * يحوّل الدراسة إلى مشروع حقيقي في موديول المشاريع، بموازنة لأول دورة ونسخة من أرقام اليوم
 */
class StudyProjectStarter
{
    public function __construct(
        protected StudyPresenter $presenter,
        protected ProjectService $projects,
        protected BudgetService $budgets
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public function start(Study $study, array $data): StudyProjectLink
    {
        $detail = $this->presenter->detail($study, Region::findOrFail($data['region_id']));
        $size = collect($detail['sizes'] ?? [])->firstWhere('id', (int) $data['size_id']);

        if ($size === null || (int) $study->cycle_days <= 0) {
            throw ValidationException::withMessages(['study' => ['أرقام الدراسة غير مكتملة في هذه الولاية. راجع النواقص أولاً.']]);
        }

        return DB::transaction(function () use ($study, $data, $detail, $size): StudyProjectLink {
            $start = Carbon::parse($data['start_date']);

            $project = $this->projects->create([
                'name'                => $data['name'],
                'status'              => ProjectStatus::Planned->value,
                'funding_type'        => $data['funding_type'] ?? FundingType::Internal->value,
                // صراحةً، وإلا وضع موديول المشاريع نسبته المقترحة للمشرفين
                'supervisors_percent' => $data['supervisors_percent'] ?? 0,
                'start_date'          => $start->toDateString(),
                'notes'               => "بدأ من دراسة: {$study->name} - {$size['name']}",
            ]);

            $end = $start->copy()->addDays($study->setup_days + $study->cycle_days - 1)->toDateString();
            $budget = $this->budgets->create([
                'name'         => "تشغيل أول {$study->cycle_name} - {$data['name']}",
                'period_type'  => BudgetPeriodType::Custom->value,
                'control_mode' => BudgetControlMode::Advisory->value,
                'start_date'   => $start->toDateString(),
                'end_date'     => $end,
                'notes'        => 'تكاليف التشغيل من الدراسة. التأسيس خارجها لأنه يُسجل أصولاً لا مصروفاً.',
                'lines'        => [[
                    'account_id'     => null,
                    'cost_center_id' => $project->cost_center_id,
                    'period_start'   => $start->toDateString(),
                    'period_end'     => $end,
                    'planned_amount' => $size['running_cost'],
                ]],
            ], (int) Auth::id());

            return StudyProjectLink::create([
                'study_id'   => $study->id,
                'project_id' => $project->id,
                'budget_id'  => $budget->id,
                'snapshot'   => ['sizes' => [$size]] + $detail,
                'created_by' => Auth::id(),
            ]);
        });
    }
}
