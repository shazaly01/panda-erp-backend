<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Models\Budget;
use App\Modules\Projects\Models\Project;
use App\Modules\Studies\Enums\StudyStatus;
use App\Modules\Studies\Http\Requests\SaveStudyRequest;
use App\Modules\Studies\Http\Requests\StartProjectRequest;
use App\Modules\Studies\Http\Requests\StoreStudyPhotoRequest;
use App\Modules\Studies\Http\Resources\StudyResource;
use App\Modules\Studies\Models\Region;
use App\Modules\Studies\Models\Study;
use App\Modules\Studies\Models\StudyProjectLink;
use App\Modules\Studies\Services\StudyPresenter;
use App\Modules\Studies\Services\StudyProjectStarter;
use App\Modules\Studies\Services\StudyReadiness;
use App\Modules\Studies\Services\StudyService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StudyController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected StudyService $service
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Study::class);

        return StudyResource::collection(
            Study::query()
                ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
                ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%' . trim((string) $request->input('search')) . '%'))
                ->orderBy('sort_order')
                ->orderBy('id')
                ->paginate(min(max($request->integer('per_page', 15), 1), 100))
        );
    }

    public function store(SaveStudyRequest $request): JsonResponse
    {
        $this->authorize('create', Study::class);

        return $this->resource($this->service->create($request->validated()))
            ->additional(['message' => 'تم حفظ الدراسة مسودة.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Study $study): StudyResource
    {
        $this->authorize('view', $study);

        return $this->resource($study);
    }

    public function update(SaveStudyRequest $request, Study $study): StudyResource
    {
        $this->authorize('update', $study);

        return $this->resource($this->service->update($study, $request->validated()))->additional(['message' => 'تم حفظ الدراسة.']);
    }

    public function destroy(Study $study): JsonResponse
    {
        $this->authorize('delete', $study);

        if ($study->status === StudyStatus::Published) {
            throw ValidationException::withMessages(['study' => ['الدراسة منشورة. أرجعها مسودة قبل حذفها.']]);
        }
        $study->delete();

        return response()->json(['message' => 'تم حذف الدراسة.']);
    }

    /** ما ينقصها قبل النشر، وفي أي ولاية تظهر */
    public function readiness(Study $study, StudyReadiness $readiness): JsonResponse
    {
        $this->authorize('view', $study);

        return response()->json(['data' => $readiness->check($study)]);
    }

    /** كما يراها مستخدم التطبيق، قبل نشرها */
    public function preview(Request $request, Study $study, StudyPresenter $presenter): JsonResponse
    {
        $this->authorize('view', $study);
        $request->validate(['region_id' => ['required', 'integer', Rule::exists('std_regions', 'id')->withoutTrashed()]]);

        $detail = $presenter->detail($study, Region::findOrFail($request->integer('region_id')));
        if ($detail === null) {
            throw ValidationException::withMessages(['study' => ['أرقام الدراسة غير مكتملة في هذه الولاية. راجع النواقص أولاً.']]);
        }

        return response()->json(['data' => $detail]);
    }

    public function changeStatus(Request $request, Study $study): StudyResource
    {
        $this->authorize('publish', $study);
        $status = StudyStatus::from($request->validate(['status' => ['required', Rule::enum(StudyStatus::class)]])['status']);

        return $this->resource($this->service->changeStatus($study, $status))->additional(['message' => "حالة الدراسة الآن: {$status->label()}."]);
    }

    public function storePhoto(StoreStudyPhotoRequest $request, Study $study): StudyResource
    {
        $this->authorize('update', $study);

        return $this->resource($this->service->replacePhoto($study, $request->file('photo')))->additional(['message' => 'تم حفظ الصورة.']);
    }

    public function startProject(StartProjectRequest $request, Study $study, StudyProjectStarter $starter): JsonResponse
    {
        $this->authorize('start', $study);

        if (! config('projects.enabled')) {
            throw ValidationException::withMessages(['study' => ['فعّل موديول المشاريع أولاً.']]);
        }
        $this->authorize('create', Project::class);
        $this->authorize('create', Budget::class);

        return response()->json([
            'data'    => $this->linkRow($starter->start($study, $request->validated())->load('project.costCenter')),
            'message' => 'بدأ المشروع، ومعه موازنة لأول دورة.',
        ], 201);
    }

    /** المشاريع التي بدأت من هذه الدراسة، بأرقامها يوم البداية */
    public function projects(Study $study): JsonResponse
    {
        $this->authorize('view', $study);
        $this->authorize('viewAny', Project::class);

        return response()->json(['data' => $study->projectLinks()->with('project.costCenter')->get()->map(fn (StudyProjectLink $link): array => $this->linkRow($link))]);
    }

    private function linkRow(StudyProjectLink $link): array
    {
        $size = $link->snapshot['sizes'][0];

        return [
            'project_id'     => $link->project_id,
            'project_name'   => $link->project->costCenter->name,
            'project_status' => $link->project->status->value,
            'budget_id'      => $link->budget_id,
            'size_name'      => $size['name'],
            'region_name'    => $link->snapshot['region']['name'],
            'prices_as_of'   => $link->snapshot['prices_as_of'],
            'planned'        => array_intersect_key($size, array_flip(['capital', 'setup_cost', 'running_cost', 'profit', 'max_loss'])),
        ];
    }

    protected function resource(Study $study): StudyResource
    {
        return new StudyResource($study->load(Study::FULL));
    }
}
