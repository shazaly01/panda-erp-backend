<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HR\Enums\SalaryRuleType;
use App\Modules\HR\Http\Requests\SalaryRule\SalaryRuleRequest;
use App\Modules\HR\Http\Resources\SalaryRuleResource;
use App\Modules\HR\Models\SalaryRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class SalaryRuleController extends Controller
{
    /**
     * تفعيل السياسة الموحدة وربطها بالصلاحيات
     */
    public function __construct()
    {
        $this->authorizeResource(SalaryRule::class, 'salary_rule');
    }

    /**
     * عرض جميع قواعد الراتب مرتبة حسب الفئة (بدلات / خصومات / مساهمات شركة)
     */
    public function index(): JsonResponse
    {
        $rules = SalaryRule::query()
            ->with([
                'account:id,code,name',
                'creditAccount:id,code,name',
                'accountMapping.account',
                'creditAccountMapping.account',
                'brackets',
            ])
            ->orderBy('category')
            ->orderBy('id')
            ->get();

        return response()->json(SalaryRuleResource::collection($rules));
    }

    /**
     * إنشاء قاعدة راتب جديدة (مع دعم الشرائح المتدرجة)
     */
    public function store(SalaryRuleRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $brackets = $validated['brackets'] ?? [];
        $ruleData = Arr::except($validated, ['brackets']);

        $salaryRule = DB::transaction(function () use ($ruleData, $brackets): SalaryRule {
            $rule = SalaryRule::create($ruleData);
            $this->syncBrackets($rule, $brackets);

            return $rule;
        });

        $salaryRule->load([
            'account:id,code,name',
            'creditAccount:id,code,name',
            'accountMapping.account',
            'creditAccountMapping.account',
            'brackets',
        ]);

        return response()->json([
            'message' => 'تم إنشاء قاعدة الراتب بنجاح',
            'data'    => new SalaryRuleResource($salaryRule),
        ], 201);
    }

    /**
     * عرض تفاصيل قاعدة معينة
     */
    public function show(SalaryRule $salaryRule): JsonResponse
    {
        $salaryRule->load([
            'account:id,code,name',
            'creditAccount:id,code,name',
            'accountMapping.account',
            'creditAccountMapping.account',
            'brackets',
        ]);

        return response()->json(new SalaryRuleResource($salaryRule));
    }

    /**
     * تحديث بيانات القاعدة (مع مزامنة الشرائح المتدرجة)
     */
    public function update(SalaryRuleRequest $request, SalaryRule $salaryRule): JsonResponse
    {
        $validated = $request->validated();
        $hasBrackets = array_key_exists('brackets', $validated);
        $brackets = $validated['brackets'] ?? [];
        $ruleData = Arr::except($validated, ['brackets']);

        DB::transaction(function () use ($salaryRule, $ruleData, $hasBrackets, $brackets): void {
            $salaryRule->update($ruleData);

            if ($salaryRule->type !== SalaryRuleType::Bracket) {
                $salaryRule->brackets()->delete();
            } elseif ($hasBrackets) {
                $this->syncBrackets($salaryRule, $brackets);
            }
        });

        $salaryRule->load([
            'account:id,code,name',
            'creditAccount:id,code,name',
            'accountMapping.account',
            'creditAccountMapping.account',
            'brackets',
        ]);

        return response()->json([
            'message' => 'تم تحديث قاعدة الراتب بنجاح',
            'data'    => new SalaryRuleResource($salaryRule),
        ]);
    }

    /**
     * مزامنة شرائح قاعدة الراتب المتدرجة
     */
    protected function syncBrackets(SalaryRule $salaryRule, array $brackets): void
    {
        if ($salaryRule->type !== SalaryRuleType::Bracket) {
            return;
        }

        $salaryRule->brackets()->delete();

        foreach (array_values($brackets) as $index => $bracket) {
            $salaryRule->brackets()->create([
                'min_amount'   => (float) $bracket['min_amount'],
                'max_amount'   => isset($bracket['max_amount']) && $bracket['max_amount'] !== '' ? (float) $bracket['max_amount'] : null,
                'rate'         => (float) $bracket['rate'],
                'fixed_amount' => isset($bracket['fixed_amount']) ? (float) $bracket['fixed_amount'] : 0.0,
                'sequence'     => isset($bracket['sequence']) ? (int) $bracket['sequence'] : ($index + 1),
            ]);
        }
    }

    /**
     * حذف القاعدة (أرشفة)
     */
    public function destroy(SalaryRule $salaryRule): JsonResponse
    {
        // منع أرشفة قاعدة تستقبل مصدراً آلياً حتى لا تتوقف مبالغ المصدر عن الدخول في المسير
        if ($salaryRule->system_source !== null) {
            return response()->json([
                'message' => "لا يمكن أرشفة هذه القاعدة لأنها مربوطة بمصدر ({$salaryRule->system_source->label()}). اربط المصدر بقاعدة أخرى أو ألغِ الربط أولاً.",
            ], 422);
        }

        $salaryRule->delete();

        return response()->json([
            'message' => 'تم أرشفة قاعدة الراتب بنجاح',
        ]);
    }
}