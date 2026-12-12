<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Sales\Http\Requests\Table\AssignTableOrderRequest;
use App\Modules\Sales\Http\Requests\Table\BulkGeneratePosTablesRequest;
use App\Modules\Sales\Http\Requests\Table\StorePosTableRequest;
use App\Modules\Sales\Http\Requests\Table\TransferTableOrderRequest;
use App\Modules\Sales\Http\Requests\Table\UpdatePosTableRequest;
use App\Modules\Sales\Http\Resources\PosTableResource;
use App\Modules\Sales\Http\Resources\SalesInvoiceResource;
use App\Modules\Sales\Models\PosTable;
use App\Modules\Sales\Models\PosTerminal;
use App\Modules\Sales\Services\PosTableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class PosTableController extends Controller
{
    public function __construct(
        protected PosTableService $posTableService
    ) {}

    /**
     * جلب قائمة طاولات نقطة البيع مع الحالة الحية لكل طاولة
     */
    public function indexByTerminal(Request $request, PosTerminal $posTerminal): AnonymousResourceCollection|JsonResponse
    {
        $this->authorize('viewAny', PosTable::class);

        $user = $request->user();
        $canManageTerminals = $user->hasRole('Super Admin') || $user->hasPermissionTo('sales.terminals.view');

        if (! $canManageTerminals && ! $posTerminal->isUserAllowed((int) $user->id)) {
            return response()->json([
                'message' => 'ليس لديك صلاحية الوصول إلى طاولات نقطة البيع المحددة.',
            ], Response::HTTP_FORBIDDEN);
        }

        $onlyActive = $request->boolean('only_active', false);
        $tables = $this->posTableService->listForTerminal($posTerminal, $onlyActive);

        $occupiedCount = $tables->filter(static fn (PosTable $t): bool => $t->activeOrder !== null)->count();
        $sections = $tables
            ->pluck('section')
            ->filter(static fn ($s): bool => is_string($s) && trim($s) !== '')
            ->unique()
            ->values()
            ->all();

        return PosTableResource::collection($tables)->additional([
            'meta' => [
                'total_count' => $tables->count(),
                'occupied_count' => $occupiedCount,
                'free_count' => $tables->count() - $occupiedCount,
                'sections' => $sections,
            ],
        ]);
    }

    public function store(StorePosTableRequest $request): JsonResponse
    {
        $this->authorize('create', PosTable::class);

        $data = $request->validated();
        $userId = (int) $request->user()->id;

        $sortOrder = isset($data['sort_order'])
            ? (int) $data['sort_order']
            : ((int) PosTable::where('pos_terminal_id', (int) $data['pos_terminal_id'])->max('sort_order') + 1);

        $table = PosTable::create([
            'pos_terminal_id' => (int) $data['pos_terminal_id'],
            'name' => trim((string) $data['name']),
            'code' => isset($data['code']) && trim((string) $data['code']) !== '' ? trim((string) $data['code']) : null,
            'section' => isset($data['section']) && trim((string) $data['section']) !== '' ? trim((string) $data['section']) : null,
            'capacity' => isset($data['capacity']) ? (int) $data['capacity'] : 4,
            'sort_order' => $sortOrder,
            'is_active' => $data['is_active'] ?? true,
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);

        $table->load($this->posTableService->tableRelations());

        return (new PosTableResource($table))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(PosTable $posTable): JsonResponse
    {
        $this->authorize('view', $posTable);

        $posTable->load($this->posTableService->tableRelations());

        return (new PosTableResource($posTable))->response();
    }

    public function update(UpdatePosTableRequest $request, PosTable $posTable): JsonResponse
    {
        $this->authorize('update', $posTable);

        $data = $request->validated();

        if (array_key_exists('is_active', $data) && ! $data['is_active']) {
            if ($posTable->activeOrder()->exists()) {
                return response()->json([
                    'message' => 'لا يمكن تعطيل طاولة عليها طلب مفتوح حالياً، يرجى تحصيل أو نقل الطلب أولاً.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $updatePayload = [
            'updated_by' => (int) $request->user()->id,
        ];

        if (array_key_exists('name', $data)) {
            $updatePayload['name'] = trim((string) $data['name']);
        }
        if (array_key_exists('code', $data)) {
            $updatePayload['code'] = $data['code'] !== null && trim((string) $data['code']) !== ''
                ? trim((string) $data['code'])
                : null;
        }
        if (array_key_exists('section', $data)) {
            $updatePayload['section'] = $data['section'] !== null && trim((string) $data['section']) !== ''
                ? trim((string) $data['section'])
                : null;
        }
        if (array_key_exists('capacity', $data) && $data['capacity'] !== null) {
            $updatePayload['capacity'] = (int) $data['capacity'];
        }
        if (array_key_exists('sort_order', $data) && $data['sort_order'] !== null) {
            $updatePayload['sort_order'] = (int) $data['sort_order'];
        }
        if (array_key_exists('is_active', $data)) {
            $updatePayload['is_active'] = (bool) $data['is_active'];
        }

        $posTable->update($updatePayload);

        if (isset($updatePayload['name'])) {
            $posTable->activeOrder()->update(['table_label' => $updatePayload['name']]);
        }

        $posTable->refresh()->load($this->posTableService->tableRelations());

        return (new PosTableResource($posTable))->response();
    }

    public function destroy(PosTable $posTable): JsonResponse
    {
        $this->authorize('delete', $posTable);

        if ($posTable->activeOrder()->exists()) {
            return response()->json([
                'message' => 'لا يمكن حذف طاولة عليها طلب مفتوح حالياً، يرجى تحصيل أو نقل الطلب أولاً.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $posTable->delete();

        return response()->json([
            'message' => 'تم حذف الطاولة بنجاح.',
        ], Response::HTTP_OK);
    }

    /**
     * توليد مجموعة طاولات سريعة لنقطة البيع بضغطة واحدة
     */
    public function bulkGenerate(BulkGeneratePosTablesRequest $request, PosTerminal $posTerminal): JsonResponse
    {
        $this->authorize('create', PosTable::class);

        $created = $this->posTableService->bulkGenerate(
            $posTerminal,
            $request->validated(),
            (int) $request->user()->id
        );

        $allTables = $this->posTableService->listForTerminal($posTerminal, false);

        return response()->json([
            'message' => $created->count() > 0
                ? "تم توليد ({$created->count()}) طاولة بنجاح."
                : 'جميع أسماء الطاولات في هذا النطاق موجودة مسبقاً.',
            'created_count' => $created->count(),
            'data' => PosTableResource::collection($allTables)->resolve($request),
        ], Response::HTTP_CREATED);
    }

    /**
     * فتح طاولة جديدة أو دمج أصناف جديدة على طاولة مشغولة بعملية ذرية آمنة
     */
    public function assignOrder(AssignTableOrderRequest $request, PosTable $posTable): JsonResponse
    {
        $this->authorize('assignOrder', $posTable);

        try {
            $result = $this->posTableService->assignOrAppendOrder(
                $posTable,
                $request->validated(),
                (int) $request->user()->id
            );

            $actionMessage = $result['action'] === 'appended'
                ? "تمت إضافة الأصناف إلى ({$result['table']->name}) بنجاح."
                : "تم فتح ({$result['table']->name}) وحفظ الطلب بنجاح.";

            return response()->json([
                'message' => $actionMessage,
                'data' => [
                    'action' => $result['action'],
                    'table' => (new PosTableResource($result['table']))->resolve($request),
                    'invoice' => (new SalesInvoiceResource($result['invoice']))->resolve($request),
                    'added_items' => $result['added_items'],
                ],
            ], Response::HTTP_OK);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * نقل طلب طاولة مفتوحة إلى طاولة فارغة أخرى
     */
    public function transfer(TransferTableOrderRequest $request, PosTable $posTable): JsonResponse
    {
        $this->authorize('transferOrder', $posTable);

        try {
            $result = $this->posTableService->transferOrder(
                $posTable,
                (int) $request->validated()['target_table_id'],
                (int) $request->user()->id
            );

            return response()->json([
                'message' => "تم نقل الطلب من ({$result['from_table']->name}) إلى ({$result['to_table']->name}) بنجاح.",
                'data' => [
                    'from_table' => (new PosTableResource($result['from_table']))->resolve($request),
                    'to_table' => (new PosTableResource($result['to_table']))->resolve($request),
                    'invoice' => (new SalesInvoiceResource($result['invoice']))->resolve($request),
                ],
            ], Response::HTTP_OK);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
}
