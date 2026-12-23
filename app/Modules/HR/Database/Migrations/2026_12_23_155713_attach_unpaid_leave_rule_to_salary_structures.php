<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const RULE_CODE = 'UNPAID_LEAVE';

    /**
     * إدراج بند خصم الإجازات غير المدفوعة (UNPAID_LEAVE_DAYS * DAILY_WAGE) في جميع هياكل الرواتب النشطة.
     * اعتماد الإجازة غير المدفوعة هو قرار الخصم نفسه، لذا يجب أن يحتويه كل هيكل حتى لا تُصرف أيامها كاملة الأجر.
     * (بخلاف الغياب الذي لا يُخصم آلياً، بل بقرار جزاء تأديبي معتمد بعد التحقيق).
     */
    public function up(): void
    {
        $ruleId = $this->resolveRuleId();

        if ($ruleId === null) {
            return;
        }

        $structureIds = DB::table('salary_structures')
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->pluck('id');

        foreach ($structureIds as $structureId) {
            $alreadyAttached = DB::table('structure_rules')
                ->where('structure_id', $structureId)
                ->where('rule_id', $ruleId)
                ->exists();

            if ($alreadyAttached) {
                continue;
            }

            // يُضاف في آخر الهيكل دون المساس بترتيب البنود القائمة
            $nextSequence = ((int) DB::table('structure_rules')
                ->where('structure_id', $structureId)
                ->max('sequence')) + 1;

            DB::table('structure_rules')->insert([
                'structure_id' => $structureId,
                'rule_id'      => $ruleId,
                'sequence'     => $nextSequence,
            ]);
        }
    }

    /**
     * عملية بيانات غير قابلة للعكس بأمان: لا يمكن التمييز بين الهياكل التي أُضيف لها البند هنا
     * وتلك التي كانت تحتويه مسبقاً (كالهيكل القياسي المزروع)، والإزالة الشاملة ستُسقط خصماً مشروعاً.
     * يُزال البند من هيكل معين عند الحاجة من شاشة هياكل الرواتب.
     */
    public function down(): void
    {
        //
    }

    /**
     * يُعيد معرف البند إن كان نشطاً بفئة استقطاع، وينشئه بتعريف SalaryRulesSeeder ذاته إن لم يكن موجوداً إطلاقاً
     * (لأن الهجرات تُنفذ عند العميل قبل البذور). البند المؤرشف أو المعطل أو المختلف الفئة قرار إداري يُحترم ولا يُربط.
     */
    protected function resolveRuleId(): ?int
    {
        $rule = DB::table('salary_rules')->where('code', self::RULE_CODE)->first();

        if ($rule === null) {
            return (int) DB::table('salary_rules')->insertGetId([
                'name'                => 'خصم الإجازات غير المدفوعة',
                'code'                => self::RULE_CODE,
                'category'            => 'deduction',
                'deduction_stage'     => 'pre_net',
                'type'                => 'formula',
                'value'               => 0,
                'formula_expression'  => 'UNPAID_LEAVE_DAYS * DAILY_WAGE',
                'account_mapping_key' => 'hr_basic_salary',
                'is_active'           => true,
                'description'         => 'أجر أيام الإجازات المعتمدة غير مدفوعة الأجر',
                'created_at'          => now(),
                'updated_at'          => now(),
            ]);
        }

        $isUsable = $rule->deleted_at === null
            && (bool) $rule->is_active
            && $rule->category === 'deduction';

        return $isUsable ? (int) $rule->id : null;
    }
};
