<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Kitchen\Http\Requests\SaveKitchenSectionRequest;
use App\Modules\Kitchen\Http\Resources\KitchenSectionResource;
use App\Modules\Kitchen\Models\KitchenSection;
use App\Modules\Kitchen\Services\HandoverService;
use App\Modules\Kitchen\Services\KitchenBoardService;
use App\Modules\Kitchen\Services\KitchenSectionService;
use App\Modules\Kitchen\Services\MaterialPresenter;
use App\Modules\Kitchen\Services\SectionResolver;
use App\Modules\Purchasing\Enums\IssueStatus;
use App\Modules\Purchasing\Http\Resources\PurchaseIssueResource;
use App\Modules\Purchasing\Models\PurchaseIssue;
use App\Modules\Purchasing\Services\PurchaseIssueService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KitchenSectionController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected KitchenSectionService $service
    ) {}

    /**
     * لوحة الأقسام: الطباخ المستلم والباقي وآخر فرق
     */
    public function index(Request $request, KitchenBoardService $board): JsonResponse
    {
        $this->authorize('viewAny', KitchenSection::class);

        $sections = KitchenSection::query()
            ->with(['costCenter', 'openShift.cook'])
            ->when($request->filled('cost_center_id'), fn ($q) => $q->where('cost_center_id', $request->integer('cost_center_id')))
            ->orderByDesc('is_active')
            ->orderBy('cost_center_id')
            ->orderBy('id')
            ->get();

        $canSeeStock = $request->user()->can('viewReports', KitchenSection::class);

        return response()->json(['data' => $sections->map(fn (KitchenSection $section): array => [
            ...(new KitchenSectionResource($section))->resolve($request),
            ...$board->summary($section, $canSeeStock || $section->show_expected),
        ])]);
    }

    public function options(): JsonResponse
    {
        $this->authorize('listOptions', KitchenSection::class);

        $sections = KitchenSection::query()->with('costCenter')->where('is_active', true)->orderBy('cost_center_id')->orderBy('name')->get();

        return response()->json(['data' => $sections->map(fn (KitchenSection $section): array => [
            'id'               => $section->id,
            'name'             => $section->name,
            'cost_center_id'   => $section->cost_center_id,
            'cost_center_name' => $section->costCenter?->name,
        ])]);
    }

    public function store(SaveKitchenSectionRequest $request): JsonResponse
    {
        $this->authorize('create', KitchenSection::class);

        return $this->resource($this->service->create($request->validated(), $request->user()->id))
            ->additional(['message' => 'تمت إضافة القسم.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(KitchenSection $section): KitchenSectionResource
    {
        $this->authorize('view', $section);

        return $this->resource($section);
    }

    public function update(SaveKitchenSectionRequest $request, KitchenSection $section): KitchenSectionResource
    {
        $this->authorize('update', $section);

        return $this->resource($this->service->update($section, $request->validated(), $request->user()->id))
            ->additional(['message' => 'تم تحديث القسم.']);
    }

    public function destroy(KitchenSection $section): JsonResponse
    {
        $this->authorize('delete', $section);

        $this->service->delete($section);

        return response()->json(['message' => 'تم حذف القسم.']);
    }

    /**
     * ورقة الجرد عند التسليم. المتوقع يظهر فقط إن سمح به إعداد القسم، حتى يُكتب العدد الحقيقي.
     */
    public function countSheet(KitchenSection $section, HandoverService $handover, MaterialPresenter $materials): JsonResponse
    {
        $this->authorize('view', $section);

        $sheet = $handover->countSheet($section);
        $described = $materials->describe(array_column($sheet, 'product_id'), $section->id);

        $rows = collect($sheet)
            ->filter(fn (array $row): bool => isset($described[$row['product_id']]))
            ->map(fn (array $row): array => [
                'product_id'   => $row['product_id'],
                'product_name' => $described[$row['product_id']]['name'],
                'is_required'  => $row['is_required'],
                'unit_id'      => $described[$row['product_id']]['unit_id'],
                'units'        => $described[$row['product_id']]['units'],
                'expected'     => $section->show_expected ? $materials->quantity($described[$row['product_id']], $row['expected']) : null,
            ])
            ->sortBy([['is_required', 'desc'], ['product_name', 'asc']])
            ->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * وجبات القسم، لتسجيل وجبة ضيافة أو وجبة تالفة
     */
    public function dishes(KitchenSection $section, SectionResolver $resolver, MaterialPresenter $materials): JsonResponse
    {
        $this->authorize('view', $section);

        $described = $materials->describe($resolver->dishes($section)->where('is_active', true)->pluck('id')->all(), $section->id);

        return response()->json(['data' => collect($described)
            ->map(fn (array $dish, int $productId): array => [
                'product_id'   => $productId,
                'product_name' => $dish['name'],
                'unit_id'      => $dish['unit_id'],
                'units'        => $dish['units'],
            ])
            ->sortBy('product_name')
            ->values()]);
    }

    /**
     * آخر إذن صرف للقسم، لتكراره من شاشة الصرف
     */
    public function lastIssue(KitchenSection $section, PurchaseIssueService $issues): JsonResponse
    {
        $this->authorize('create', PurchaseIssue::class);

        $id = PurchaseIssue::query()->where('kitchen_section_id', $section->id)->where('status', IssueStatus::ISSUED->value)->latest('id')->value('id');

        return response()->json(['data' => $id !== null ? new PurchaseIssueResource($issues->find((int) $id)) : null]);
    }

    protected function resource(KitchenSection $section): KitchenSectionResource
    {
        return new KitchenSectionResource($section->load(['costCenter', 'expenseAccount', 'openShift.cook', 'items.category', 'items.product.units.unit']));
    }
}
