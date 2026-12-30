<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Kitchen\Http\Requests\StoreSectionMovementRequest;
use App\Modules\Kitchen\Models\KitchenMovement;
use App\Modules\Kitchen\Models\KitchenSection;
use App\Modules\Kitchen\Services\SectionMovementService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;

class KitchenMovementController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected SectionMovementService $service
    ) {}

    public function store(StoreSectionMovementRequest $request, KitchenSection $section): JsonResponse
    {
        $this->authorize('create', KitchenMovement::class);

        $movement = $this->service->create($section, $request->validated(), $request->user()->id);

        return response()->json([
            'message' => "تم تسجيل {$movement->type->label()}.",
            'data'    => ['id' => $movement->id, 'type' => $movement->type->value],
        ], 201);
    }

    public function destroy(KitchenMovement $movement): JsonResponse
    {
        $this->authorize('delete', $movement);

        $this->service->delete($movement);

        return response()->json(['message' => 'تم الحذف.']);
    }
}
