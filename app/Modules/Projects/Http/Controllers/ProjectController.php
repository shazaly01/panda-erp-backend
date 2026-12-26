<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Projects\Http\Requests\SettleProjectRequest;
use App\Modules\Projects\Http\Requests\StoreProjectRequest;
use App\Modules\Projects\Http\Requests\UpdateProjectRequest;
use App\Modules\Projects\Http\Resources\ProjectResource;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Services\ProjectReportService;
use App\Modules\Projects\Services\ProjectService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ProjectController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected ProjectService $service
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Project::class);

        $projects = Project::query()
            ->with(['costCenter', 'supervisors'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = trim((string) $request->input('search'));
                $q->whereHas('costCenter', fn ($c) => $c->where(fn ($w) => $w->where('name', 'like', "%{$term}%")->orWhere('code', 'like', "%{$term}%")));
            })
            ->latest('id')
            ->paginate(min(max($request->integer('per_page', 15), 1), 100));

        return ProjectResource::collection($projects);
    }

    /**
     * إيراد كل مشروع ومصروفه وربحه لسنة، وهل حُسب نصيب مشرفيه
     */
    public function yearOverview(SettleProjectRequest $request, ProjectReportService $reports): JsonResponse
    {
        $this->authorize('viewAny', Project::class);

        return response()->json(['data' => $reports->yearOverview(FiscalYear::findOrFail($request->validated('fiscal_year_id')))]);
    }

    public function store(StoreProjectRequest $request): JsonResponse
    {
        $this->authorize('create', Project::class);

        return $this->resource($this->service->create($request->validated()))
            ->additional(['message' => 'تمت إضافة المشروع.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Project $project): ProjectResource
    {
        $this->authorize('view', $project);

        return $this->resource($project->load([
            'settlements' => fn ($q) => $q->with(['fiscalYear', 'lines'])->latest('id'),
        ]));
    }

    public function update(UpdateProjectRequest $request, Project $project): ProjectResource
    {
        $this->authorize('update', $project);

        return $this->resource($this->service->update($project, $request->validated()))->additional(['message' => 'تم تحديث المشروع.']);
    }

    public function destroy(Project $project): JsonResponse
    {
        $this->authorize('delete', $project);

        $this->service->delete($project);

        return response()->json(['message' => 'تم حذف المشروع، ومركز تكلفته باقٍ بحركاته.']);
    }

    protected function resource(Project $project): ProjectResource
    {
        return new ProjectResource($project->load(['costCenter', 'supervisors']));
    }
}
