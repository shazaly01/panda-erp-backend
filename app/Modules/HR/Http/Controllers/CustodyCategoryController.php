<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HR\Http\Requests\Custody\CustodyCategoryRequest;
use App\Modules\HR\Http\Resources\CustodyCategoryResource;
use App\Modules\HR\Models\CustodyCategory;
use App\Modules\HR\Services\CustodyCategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use RuntimeException;

class CustodyCategoryController extends Controller
{
    public function __construct(
        protected readonly CustodyCategoryService $categoryService
    ) {}

    public function index(Request $request): AnonymousResourceCollection|JsonResponse
    {
        $this->authorize('viewAny', CustodyCategory::class);

        if ($request->boolean('all')) {
            $categories = $this->categoryService->listActive();

            return response()->json([
                'data' => CustodyCategoryResource::collection($categories),
            ]);
        }

        $perPage = (int) $request->input('per_page', 15);
        $categories = $this->categoryService->paginate(
            $request->only(['search', 'is_active']),
            $perPage
        );

        return CustodyCategoryResource::collection($categories);
    }

    public function store(CustodyCategoryRequest $request): JsonResponse
    {
        $this->authorize('create', CustodyCategory::class);

        $category = $this->categoryService->create($request->validated());

        return response()->json([
            'message' => 'تم إضافة تصنيف العهدة بنجاح.',
            'data' => new CustodyCategoryResource($category),
        ], 201);
    }

    public function show(CustodyCategory $custodyCategory): JsonResponse
    {
        $this->authorize('view', $custodyCategory);

        $custodyCategory->loadCount('custodies');

        return response()->json([
            'data' => new CustodyCategoryResource($custodyCategory),
        ]);
    }

    public function update(CustodyCategoryRequest $request, CustodyCategory $custodyCategory): JsonResponse
    {
        $this->authorize('update', $custodyCategory);

        $updated = $this->categoryService->update($custodyCategory, $request->validated());

        return response()->json([
            'message' => 'تم تحديث تصنيف العهدة بنجاح.',
            'data' => new CustodyCategoryResource($updated),
        ]);
    }

    public function destroy(CustodyCategory $custodyCategory): JsonResponse
    {
        $this->authorize('delete', $custodyCategory);

        try {
            $this->categoryService->delete($custodyCategory);

            return response()->json([
                'message' => 'تم حذف تصنيف العهدة بنجاح.',
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
