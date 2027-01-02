<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Studies\Http\Requests\SaveRegionRequest;
use App\Modules\Studies\Models\Price;
use App\Modules\Studies\Models\Region;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RegionController extends Controller
{
    use AuthorizesRequests;

    private const FIELDS = ['id', 'name', 'is_active', 'sort_order'];

    public function index(): JsonResponse
    {
        $this->authorize('viewAny', Region::class);

        return response()->json(['data' => Region::query()->ordered()->get(self::FIELDS)]);
    }

    public function store(SaveRegionRequest $request): JsonResponse
    {
        $this->authorize('create', Region::class);

        return response()->json(['data' => Region::create($request->validated())->refresh()->only(self::FIELDS), 'message' => 'تمت إضافة الولاية.'], 201);
    }

    public function update(SaveRegionRequest $request, Region $region): JsonResponse
    {
        $this->authorize('update', $region);
        $region->update($request->validated());

        return response()->json(['data' => $region->only(self::FIELDS), 'message' => 'تم حفظ الولاية.']);
    }

    public function destroy(Region $region): JsonResponse
    {
        $this->authorize('delete', $region);

        if (DB::table('std_study_regions')->where('region_id', $region->id)->exists() || Price::where('region_id', $region->id)->exists()) {
            throw ValidationException::withMessages(['region' => ['للولاية أسعار أو دراسات. أغلقها بدلاً من حذفها.']]);
        }
        $region->delete();

        return response()->json(['message' => 'تم حذف الولاية.']);
    }
}
