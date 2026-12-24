<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Requests\StoreAccountMappingRequest;
use App\Modules\Accounting\Http\Requests\UpdateAccountMappingRequest;
use App\Modules\Accounting\Http\Resources\AccountMappingResource;
use App\Modules\Accounting\Http\Resources\AccountResource;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Accounting\Services\AccountMappingService;
use App\Modules\HR\Models\SalaryRule;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class AccountMappingController extends Controller
{
    protected AccountMappingService $mappingService;

    public function __construct(AccountMappingService $mappingService)
    {
        $this->mappingService = $mappingService;
    }

    /**
     * عرض جميع إعدادات الربط الحالية
     */
    public function index(): JsonResponse
    {
        $this->authorize('viewAny', AccountMapping::class);

        $mappings = AccountMapping::with('account')
            ->orderBy('id')
            ->get();

        return response()->json(AccountMappingResource::collection($mappings));
    }

    /**
     * إنشاء مفتاح ربط محاسبي مخصص جديد (لإتاحة إضافة حسابات خاصة بكل شركة بمرونة)
     */
    public function store(StoreAccountMappingRequest $request): JsonResponse
    {
        $this->authorize('create', AccountMapping::class);

        $validated = $request->validated();
        $branchId = isset($validated['branch_id']) && $validated['branch_id'] !== null
            ? (int) $validated['branch_id']
            : null;

        // إذا كان هناك مفتاح مخصص محذوف ناعماً بنفس key و branch_id، نعيد تفعيله وتحديثه بأمان
        $trashed = AccountMapping::onlyTrashed()
            ->where('key', $validated['key'])
            ->where(function ($q) use ($branchId): void {
                if ($branchId !== null) {
                    $q->where('branch_id', $branchId);
                } else {
                    $q->whereNull('branch_id');
                }
            })
            ->first();

        if ($trashed) {
            $trashed->restore();
            $trashed->update([
                'name'       => $validated['name'],
                'account_id' => (int) $validated['account_id'],
                'is_system'  => false,
            ]);
            $mapping = $trashed;
        } else {
            $mapping = AccountMapping::create([
                'key'        => $validated['key'],
                'name'       => $validated['name'],
                'account_id' => (int) $validated['account_id'],
                'branch_id'  => $branchId,
                'is_system'  => false,
            ]);
        }

        $this->forgetMappingCache($mapping);

        return response()->json([
            'message' => 'تم إنشاء مفتاح الربط المحاسبي المخصص بنجاح',
            'data'    => new AccountMappingResource($mapping->load('account')),
        ], 201);
    }

    /**
     * تحديث توجيه حساب معين (مع تحديث الاسم للمفاتيح المخصصة ومسح الكاش فوراً)
     */
    public function update(UpdateAccountMappingRequest $request, $id): JsonResponse
    {
        $mapping = AccountMapping::findOrFail($id);
        $this->authorize('update', $mapping);

        $validated = $request->validated();

        $payload = [
            'account_id' => (int) $validated['account_id'],
        ];

        // السماح بتعديل الاسم التوضيحي للمفاتيح المخصصة فقط مع إبقاء المفاتيح النظامية محمية
        if (!$mapping->is_system && array_key_exists('name', $validated) && filled($validated['name'])) {
            $payload['name'] = trim((string) $validated['name']);
        }

        $mapping->update($payload);
        $this->forgetMappingCache($mapping);

        return response()->json([
            'message' => 'تم تحديث توجيه الحساب بنجاح',
            'data'    => new AccountMappingResource($mapping->load('account')),
        ]);
    }

    /**
     * حذف مفتاح ربط محاسبي مخصص (مع منع حذف المفاتيح النظامية أو المستخدمة في قواعد الرواتب)
     */
    public function destroy($id): JsonResponse
    {
        $mapping = AccountMapping::findOrFail($id);
        $this->authorize('delete', $mapping);

        if ($mapping->is_system) {
            return response()->json([
                'message' => 'لا يمكن حذف مفتاح ربط نظامي أساسي؛ يمكنك فقط تغيير الحساب المرتبط به.',
            ], 422);
        }

        $usedInSalaryRules = SalaryRule::query()
            ->where('account_mapping_key', $mapping->key)
            ->orWhere('credit_account_mapping_key', $mapping->key)
            ->exists();

        if ($usedInSalaryRules) {
            return response()->json([
                'message' => 'لا يمكن حذف هذا المفتاح لأنه مستخدم حالياً في قاعدة راتب واحدة على الأقل.',
            ], 422);
        }

        $this->forgetMappingCache($mapping);
        $mapping->delete();

        return response()->json([
            'message' => 'تم حذف مفتاح الربط المخصص بنجاح',
        ]);
    }

    /**
     * مسار مخصص لجلب الحسابات المسموح بها لموديول معين
     * GET /api/accounting/account-mappings/allowed-accounts/{key}
     */
    public function allowedAccounts(string $key): JsonResponse
    {
        try {
            $accounts = $this->mappingService->getAllowedAccounts($key);

            return response()->json([
                'data' => $accounts,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 404);
        }
    }

    /**
     * جلب الحسابات المرشحة للربط وتغذية الواجهة الأمامية بها
     * الافتراضي: الحسابات الحركية. مع ?group=1: الحسابات الرئيسية لمفاتيح المجلّدات (مثل مجلّد الخزائن والبنوك)
     */
    public function candidates(Request $request): JsonResponse
    {
        $accounts = Account::where('is_transactional', !$request->boolean('group'))
            ->where('is_active', true)
            ->orderBy('code')
            ->get();

        return response()->json(AccountResource::collection($accounts));
    }

    /**
     * مسح كاش الربط المحاسبي فور تعديل أو إنشاء أو حذف المفتاح
     */
    protected function forgetMappingCache(AccountMapping $mapping): void
    {
        Cache::forget("account_mapping_{$mapping->key}_{$mapping->branch_id}");
        Cache::forget("account_mapping_{$mapping->key}_");
    }
}
