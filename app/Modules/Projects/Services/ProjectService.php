<?php

declare(strict_types=1);

namespace App\Modules\Projects\Services;

use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Services\CostCenterService;
use App\Modules\Accounting\Services\Subledger\PartyRegistry;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProjectService
{
    public function __construct(
        protected CostCenterService $costCenters
    ) {}

    /**
     * مشروع جديد بمركز تكلفة جديد يُنشأ معه، أو فوق مركز قائم بحركاته
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): Project
    {
        return DB::transaction(function () use ($data): Project {
            $center = ! empty($data['cost_center_id'])
                ? CostCenter::query()->lockForUpdate()->findOrFail($data['cost_center_id'])
                : $this->costCenters->createCostCenter([
                    'name'      => $data['name'],
                    'parent_id' => $data['parent_cost_center_id'] ?? null,
                    'is_active' => true,
                ]);

            $this->assertCenterIsFree($center);

            $project = Project::create([
                ...collect($data)->only(['status', 'funding_type', 'start_date', 'end_date', 'notes'])->all(),
                'cost_center_id'      => $center->id,
                'supervisors_percent' => $data['supervisors_percent'] ?? config("projects.default_supervisors_percent.{$data['funding_type']}"),
                'opening_loss'        => $data['opening_loss'] ?? 0,
                'created_by'          => Auth::id(),
            ]);

            $this->syncSupervisors($project, $data['supervisors'] ?? []);

            return $project->refresh();
        });
    }

    /**
     * النسب الجديدة تسري على التسويات القادمة فقط، والتسويات المعتمدة محفوظة بأرقامها
     *
     * @param array<string, mixed> $data
     */
    public function update(Project $project, array $data): Project
    {
        return DB::transaction(function () use ($project, $data): Project {
            if (isset($data['opening_loss']) && (float) $data['opening_loss'] !== (float) $project->opening_loss && $project->approvedSettlements()->exists()) {
                throw ValidationException::withMessages(['opening_loss' => ['لا تتغير الخسارة السابقة بعد أول تسوية للمشروع.']]);
            }

            if (isset($data['name']) && $data['name'] !== $project->costCenter->name) {
                $this->costCenters->updateCostCenter($project->costCenter, ['name' => $data['name']]);
            }

            $project->update([
                ...collect($data)->only(['status', 'funding_type', 'supervisors_percent', 'opening_loss', 'start_date', 'end_date', 'notes'])->all(),
                'updated_by' => Auth::id(),
            ]);

            if (array_key_exists('supervisors', $data)) {
                $this->syncSupervisors($project, $data['supervisors'] ?? []);
            }

            return $project->refresh();
        });
    }

    /**
     * حذف البطاقة فقط، ومركز التكلفة يبقى بحركاته
     */
    public function delete(Project $project): void
    {
        if ($project->settlements()->exists()) {
            throw ValidationException::withMessages(['project' => ['للمشروع تسويات مشرفين مسجلة. أنهِ المشروع بدلاً من حذفه.']]);
        }

        $project->delete();
    }

    /**
     * مشروعان في فرع واحد من الشجرة يُحتسب ربح أحدهما داخل الآخر، فيُدفع نصيب المشرفين مرتين
     */
    protected function assertCenterIsFree(CostCenter $center): void
    {
        $related = [
            ...CostCenter::subtreeIds($center->id),
            ...CostCenter::withTrashed()->whereAncestorOf($center->id)->pluck('id')->all(),
        ];

        $other = Project::query()->with('costCenter')->whereIn('cost_center_id', $related)->first();

        if ($other !== null) {
            throw ValidationException::withMessages(['cost_center_id' => [
                $other->cost_center_id === $center->id
                    ? "مركز التكلفة ({$center->name}) مسجل كمشروع من قبل."
                    : "مركز التكلفة ({$center->name}) في نفس فرع المشروع ({$other->costCenter->name})، فيتداخل ربحهما.",
            ]]);
        }
    }

    /**
     * @param array<int, array{party_type: string, party_id: int, share_percent: float}> $supervisors
     */
    protected function syncSupervisors(Project $project, array $supervisors): void
    {
        $allowed = SubledgerType::ProjectSupervisor->partyClasses();
        $rows = [];

        foreach ($supervisors as $index => $supervisor) {
            $class = PartyRegistry::normalize($supervisor['party_type']);
            $party = $class !== null && in_array($class, $allowed, true) ? $class::query()->find((int) $supervisor['party_id']) : null;

            if ($party === null) {
                throw ValidationException::withMessages(["supervisors.{$index}.party_id" => ['المشرف غير موجود. اختره من المساهمين أو الموظفين أو الشركاء.']]);
            }

            $key = "{$class}#{$party->getKey()}";
            if (isset($rows[$key])) {
                throw ValidationException::withMessages(["supervisors.{$index}.party_id" => ['المشرف مكرر.']]);
            }

            $rows[$key] = ['party_type' => $class, 'party_id' => $party->getKey(), 'share_percent' => $supervisor['share_percent']];
        }

        if ($rows !== [] && (int) round(array_sum(array_column($rows, 'share_percent')) * 100) !== 10000) {
            throw ValidationException::withMessages(['supervisors' => ['مجموع حصص المشرفين يجب أن يساوي 100%.']]);
        }

        $project->supervisors()->delete();
        $project->supervisors()->createMany(array_values($rows));
    }
}
