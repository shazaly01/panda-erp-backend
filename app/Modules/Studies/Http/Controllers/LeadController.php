<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Studies\Http\Requests\UpdateLeadRequest;
use App\Modules\Studies\Http\Resources\LeadResource;
use App\Modules\Studies\Models\Lead;
use App\Modules\Studies\Services\LeadService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class LeadController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected LeadService $service
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Lead::class);

        $leads = Lead::query()
            ->with(['study', 'region', 'supplier'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('study_id'), fn ($q) => $q->where('study_id', $request->integer('study_id')))
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = trim((string) $request->input('search'));
                $q->where(fn ($w) => $w->where('name', 'like', "%{$term}%")
                    ->orWhere('phone', 'like', '%' . ltrim($term, '0') . '%')
                    ->orWhere('id', $term));
            })
            ->latest('id')
            ->paginate(min(max($request->integer('per_page', 15), 1), 100));

        return LeadResource::collection($leads)->additional(['summary' => $this->service->summary()]);
    }

    public function update(UpdateLeadRequest $request, Lead $lead): LeadResource
    {
        $this->authorize('update', $lead);

        return (new LeadResource($this->service->update($lead, $request->validated())->load(['study', 'region', 'supplier'])))
            ->additional(['message' => 'تم حفظ الطلب.']);
    }
}
