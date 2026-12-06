<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Controllers;

use App\Enums\DocumentType;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\User;
use App\Modules\Inventory\Http\Requests\Categories\StoreCategoryRequest;
use App\Modules\Inventory\Http\Requests\Categories\UpdateCategoryRequest;
use App\Modules\Inventory\Http\Resources\CategoryResource;
use App\Modules\Inventory\Models\Category;
use App\Services\DocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class CategoryController extends Controller
{
    public function __construct(
        protected DocumentService $documentService
    ) {}

    /**
     * عرض قائمة التصنيفات
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Category::class);

        $query = Category::query()
            ->with(['parent', 'children.image', 'image'])
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = $request->search;
                $q->where(function ($sub) use ($search) {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%");
                });
            })
            ->when($request->filled('is_active'), function ($q) use ($request) {
                $q->where('is_active', $request->boolean('is_active'));
            })
            ->when($request->has('is_parent'), function ($q) use ($request) {
                if ($request->boolean('is_parent')) {
                    $q->whereNull('parent_id');
                }
            });

        if ($request->boolean('all')) {
            $categories = $query->get()->sortBy('full_path', SORT_NATURAL | SORT_FLAG_CASE)->values();
        } else {
            $categories = $query->latest()->paginate($request->integer('per_page', 15));
        }

        return CategoryResource::collection($categories);
    }

    /**
     * إنشاء تصنيف جديد مع رفع صورته الاختيارية
     */
    public function store(StoreCategoryRequest $request): JsonResponse
    {
        $this->authorize('create', Category::class);

        $category = DB::transaction(function () use ($request): Category {
            $data = $request->validated();
            unset($data['image']);

            $category = Category::create($data);

            $this->syncCategoryImage(
                $category,
                $request->file('image'),
                false,
                (int) $request->user()->id
            );

            return $category->load(['parent', 'children.image', 'image']);
        });

        return response()->json([
            'message' => 'تم إنشاء التصنيف بنجاح.',
            'data' => new CategoryResource($category),
        ], 201);
    }

    /**
     * عرض تفاصيل تصنيف معين
     */
    public function show(Category $category): CategoryResource
    {
        $this->authorize('view', $category);

        return new CategoryResource($category->load(['parent', 'children.image', 'image']));
    }

    /**
     * تعديل تصنيف مع مزامنة صورته (استبدال أو حذف من القرص عند الطلب)
     */
    public function update(UpdateCategoryRequest $request, Category $category): JsonResponse
    {
        $this->authorize('update', $category);

        $updatedCategory = DB::transaction(function () use ($request, $category): Category {
            $data = $request->validated();
            $removeImage = (bool) ($data['remove_image'] ?? false);
            unset($data['image'], $data['remove_image']);

            if ($data !== []) {
                $category->update($data);
            }

            $this->syncCategoryImage(
                $category,
                $request->file('image'),
                $removeImage,
                (int) $request->user()->id
            );

            return $category->fresh(['parent', 'children.image', 'image']);
        });

        return response()->json([
            'message' => 'تم تحديث التصنيف بنجاح.',
            'data' => new CategoryResource($updatedCategory),
        ]);
    }

    /**
     * حذف تصنيف مع الحذف النهائي لصورته المؤرشفة من القرص
     */
    public function destroy(Category $category): JsonResponse
    {
        $this->authorize('delete', $category);

        DB::transaction(function () use ($category): void {
            $this->deleteCategoryDocuments($category);
            $category->delete();
        });

        return response()->json([
            'message' => 'تم حذف التصنيف بنجاح.',
        ]);
    }

    /**
     * مزامنة صورة التصنيف مع محرك الأرشفة المركزي (رفع جديد أو حذف القديم من القرص)
     */
    protected function syncCategoryImage(
        Category $category,
        ?UploadedFile $image,
        bool $removeImage = false,
        ?int $userId = null
    ): void {
        if (! ($image instanceof UploadedFile) && ! $removeImage) {
            return;
        }

        $existingImages = Document::withTrashed()
            ->where('documentable_type', Category::class)
            ->where('documentable_id', $category->id)
            ->where('document_type', DocumentType::CATEGORY_IMAGE->value)
            ->get();

        foreach ($existingImages as $existingImage) {
            $this->documentService->forceDeleteDocument($existingImage);
        }

        if ($image instanceof UploadedFile) {
            $resolvedUserId = $userId
                ?? (auth()->id() ? (int) auth()->id() : null)
                ?? (int) User::query()->value('id');

            $this->documentService->uploadDocument(
                $image,
                $category->name,
                DocumentType::CATEGORY_IMAGE,
                'category',
                (int) $category->id,
                $resolvedUserId
            );
        }
    }

    /**
     * الحذف النهائي لكافة الصور والمستندات المرتبطة بالتصنيف عند حذفه
     */
    protected function deleteCategoryDocuments(Category $category): void
    {
        $documents = Document::withTrashed()
            ->where('documentable_type', Category::class)
            ->where('documentable_id', $category->id)
            ->get();

        foreach ($documents as $document) {
            $this->documentService->forceDeleteDocument($document);
        }
    }
}