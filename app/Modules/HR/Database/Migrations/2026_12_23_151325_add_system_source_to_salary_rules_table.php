<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ربط قاعدة الراتب صراحةً بمصدر مالي آلي في النظام (أقساط السلف، الجزاءات، المكافآت، البدلات والاستقطاعات المتغيرة)
     * بحيث تستقبل القاعدة مبالغ هذا المصدر دون الاعتماد على أكواد نصية ثابتة. لكل مصدر قاعدة واحدة فقط.
     */
    public function up(): void
    {
        Schema::table('salary_rules', function (Blueprint $table): void {
            $table->string('system_source', 40)
                ->nullable()
                ->after('type')
                ->unique()
                ->comment('المصدر الآلي الذي تستقبل هذه القاعدة مبالغه (SalaryRuleSystemSource)');
        });

        $this->bindLegacyCodes();
    }

    public function down(): void
    {
        Schema::table('salary_rules', function (Blueprint $table): void {
            $table->dropUnique(['system_source']);
            $table->dropColumn('system_source');
        });
    }

    /**
     * التوافقية الخلفية: ربط القواعد القائمة التي كان المحرك السابق يغذيها عبر أكوادها بمصادرها الجديدة
     * (قاعدة من نوع مدخل خارجي، نشطة وغير مؤرشفة، وبفئة متوافقة) حتى يستمر سلوك المنشآت الحالية دون إعادة ضبط.
     */
    protected function bindLegacyCodes(): void
    {
        $legacyBindings = [
            // LOAN: قاعدة السلف المزروعة افتراضياً والتي لم يكن المحرك السابق يغذيها رغم وجودها في الهيكل القياسي
            'loan_installment'   => ['codes' => ['LOAN_DEDUCTION', 'LOAN'], 'category' => 'deduction'],
            'penalty'            => ['codes' => ['PENALTY'], 'category' => 'deduction'],
            'bonus'              => ['codes' => ['BONUS'], 'category' => 'allowance'],
            'variable_allowance' => ['codes' => ['VARIABLE_ALLOWANCE', 'ALLOWANCE'], 'category' => 'allowance'],
            'variable_deduction' => ['codes' => ['VARIABLE_DEDUCTION', 'DEDUCTION'], 'category' => 'deduction'],
        ];

        foreach ($legacyBindings as $source => $binding) {
            foreach ($binding['codes'] as $code) {
                $ruleId = DB::table('salary_rules')
                    ->where('code', $code)
                    ->where('type', 'input')
                    ->where('category', $binding['category'])
                    ->whereNull('deleted_at')
                    ->whereNull('system_source')
                    ->value('id');

                if ($ruleId !== null) {
                    DB::table('salary_rules')
                        ->where('id', $ruleId)
                        ->update(['system_source' => $source]);

                    break;
                }
            }
        }
    }
};
