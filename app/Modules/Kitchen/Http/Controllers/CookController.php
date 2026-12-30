<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Kitchen\Http\Requests\SaveCookRequest;
use App\Modules\Kitchen\Http\Resources\CookResource;
use App\Modules\Kitchen\Models\Cook;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CookController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Cook::class);

        $cooks = Cook::query()
            ->with(['section', 'employee', 'openShift.section'])
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%' . trim((string) $request->input('search')) . '%'))
            ->when($request->filled('section_id'), fn ($q) => $q->where('section_id', $request->integer('section_id')))
            ->when($request->filled('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->paginate(min(max($request->integer('per_page', 15), 1), 200));

        return CookResource::collection($cooks);
    }

    public function store(SaveCookRequest $request): JsonResponse
    {
        $this->authorize('create', Cook::class);

        $userId = $request->user()->id;
        $cook = Cook::create(['is_active' => true, ...$request->validated(), 'created_by' => $userId, 'updated_by' => $userId]);

        return $this->resource($cook)->additional(['message' => 'تمت إضافة الطباخ.'])->response()->setStatusCode(201);
    }

    public function update(SaveCookRequest $request, Cook $cook): JsonResponse
    {
        $this->authorize('update', $cook);

        if ($request->has('is_active') && ! $request->boolean('is_active') && $cook->openShift()->exists()) {
            return response()->json(['message' => 'الطباخ مستلم الآن. سلّم عهدته أولاً ثم أوقفه.'], 422);
        }

        $cook->update([...$request->validated(), 'updated_by' => $request->user()->id]);

        return $this->resource($cook)->additional(['message' => 'تم تحديث الطباخ.'])->response();
    }

    public function destroy(Cook $cook): JsonResponse
    {
        $this->authorize('delete', $cook);

        if ($cook->shifts()->exists()) {
            return response()->json(['message' => 'الطباخ له ورديات مسجلة فلا يُحذف. يمكنك إيقافه.'], 422);
        }

        $cook->delete();

        return response()->json(['message' => 'تم حذف الطباخ.']);
    }

    protected function resource(Cook $cook): CookResource
    {
        return new CookResource($cook->load(['section', 'employee', 'openShift.section']));
    }
}
