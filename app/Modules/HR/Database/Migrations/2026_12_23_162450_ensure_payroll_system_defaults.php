<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * ضمان الحد الأدنى من بيانات النظام اللازمة لعمل محرك الرواتب والجزاءات في المنشآت القائمة دون تشغيل أي Seeder:
     * 1. تسلسل ترقيم الجزاءات التأديبية (بدونه يفشل تسجيل أي مخالفة لأن خدمة الترقيم ترفض المستندات غير المهيأة).
     * 2. بند استقبال لكل مصدر مالي آلي غير مربوط (بدونه يتوقف المسير برسالة "لا يوجد بند مستقبِل").
     * العملية إضافية بالكامل: لا تُعدّل أي تسلسل أو بند قائم.
     */
    public function up(): void
    {
        $this->ensureDisciplinaryActionSequence();
        $this->ensureSystemSourceRules();
    }

    /**
     * عملية بيانات غير قابلة للعكس بأمان: بعد التنفيذ قد تُسجَّل جزاءات بالترقيم وحركات على البنود المنشأة،
     * وحذفها سيُعطّل الترقيم ويكسر المسيرات المرحّلة. تُعطّل البنود عند الحاجة من شاشة قواعد الرواتب.
     */
    public function down(): void
    {
        //
    }

    /**
     * إنشاء تسلسل ترقيم الجزاءات إن لم يوجد، بدءاً من أعلى رقم مسجل فعلاً للسنة الحالية
     * (الأرقام السابقة صدرت بنفس الصيغة DA-سنة-رقم من المسار الاحتياطي القديم)، فلا يتكرر أي رقم.
     */
    protected function ensureDisciplinaryActionSequence(): void
    {
        $exists = DB::table('sequences')
            ->where('model', 'hr_disciplinary_action')
            ->whereNull('branch_id')
            ->exists();

        if ($exists) {
            return;
        }

        $now = now();
        $prefix = "DA-{$now->year}-";

        $maxExisting = DB::table('hr_employee_disciplinary_actions')
            ->where('number', 'like', $prefix . '%')
            ->pluck('number')
            ->map(fn ($number): int => (int) substr((string) $number, strlen($prefix)))
            ->max();

        DB::table('sequences')->insert([
            'model'           => 'hr_disciplinary_action',
            'branch_id'       => null,
            'format'          => 'DA-{Y}-{00000}',
            'reset_frequency' => 'yearly',
            'next_value'      => ((int) $maxExisting) + 1,
            'current_year'    => $now->year,
            'current_month'   => $now->month,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
    }

    /**
     * إنشاء بند استقبال لكل مصدر آلي لا يملك بنداً مربوطاً، بشرط ألا يكون كود البند مستخدماً (ولو في بند مؤرشف).
     * إن كان الكود مستخدماً في بند غير متوافق، يُترك القرار للمسؤول ويبقى المحرك يوقف المسير برسالة واضحة.
     * البند المنشأ يُطبَّق آلياً على الموظفين الذين لديهم مبالغ من مصدره حتى لو لم يكن ضمن الهيكل.
     */
    protected function ensureSystemSourceRules(): void
    {
        $definitions = [
            'loan_installment' => [
                'name'                => 'السلفيات',
                'code'                => 'LOAN',
                'category'            => 'deduction',
                'deduction_stage'     => 'post_net',
                'account_mapping_key' => 'hr_employee_loans',
                'description'         => 'أقساط السلف الشهرية المستحقة',
            ],
            'penalty' => [
                'name'                => 'الجزاءات',
                'code'                => 'PENALTY',
                'category'            => 'deduction',
                'deduction_stage'     => 'pre_net',
                'account_mapping_key' => 'hr_penalties_income',
                'description'         => 'الجزاءات التأديبية المعتمدة والجزاءات المالية اليدوية',
            ],
            'bonus' => [
                'name'                => 'المكافآت والحوافز',
                'code'                => 'BONUS',
                'category'            => 'allowance',
                'deduction_stage'     => 'pre_net',
                'account_mapping_key' => 'hr_other_allowances',
                'description'         => 'تستقبل آلياً الحوافز والمكافآت المتغيرة المسجلة على الموظف',
            ],
            'variable_allowance' => [
                'name'                => 'البدلات المتغيرة',
                'code'                => 'VARIABLE_ALLOWANCE',
                'category'            => 'allowance',
                'deduction_stage'     => 'pre_net',
                'account_mapping_key' => 'hr_other_allowances',
                'description'         => 'تستقبل آلياً البدلات المتغيرة المسجلة على الموظف',
            ],
            'variable_deduction' => [
                'name'                => 'الاستقطاعات المتغيرة',
                'code'                => 'VARIABLE_DEDUCTION',
                'category'            => 'deduction',
                'deduction_stage'     => 'post_net',
                'account_mapping_key' => 'hr_other_deductions_payable',
                'description'         => 'تستقبل آلياً الاستقطاعات المتغيرة المسجلة على الموظف',
            ],
        ];

        foreach ($definitions as $source => $definition) {
            $sourceAlreadyBound = DB::table('salary_rules')
                ->where('system_source', $source)
                ->exists();

            $codeTaken = DB::table('salary_rules')
                ->where('code', $definition['code'])
                ->exists();

            if ($sourceAlreadyBound || $codeTaken) {
                continue;
            }

            DB::table('salary_rules')->insert(array_merge($definition, [
                'type'          => 'input',
                'system_source' => $source,
                'value'         => 0,
                'is_active'     => true,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]));
        }
    }
};
