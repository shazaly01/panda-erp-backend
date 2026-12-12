<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة الربط المباشر مع شجرة الحسابات (account_id و credit_account_id) في جدول قواعد الرواتب
     * لتوجيه أي بند راتب مباشرة لحسابه المحاسبي دون الحاجة لمفتاح وسيط في account_mappings
     */
    public function up(): void
    {
        Schema::table('salary_rules', function (Blueprint $table): void {
            if (!Schema::hasColumn('salary_rules', 'account_id')) {
                $table->foreignId('account_id')
                    ->nullable()
                    ->after('formula_expression')
                    ->constrained('accounts')
                    ->nullOnDelete()
                    ->comment('الحساب المحاسبي المباشر من شجرة الحسابات (مصروف للاستحقاق/المساهمة أو التزام للاستقطاع)');
            }

            if (!Schema::hasColumn('salary_rules', 'credit_account_id')) {
                $table->foreignId('credit_account_id')
                    ->nullable()
                    ->after('account_id')
                    ->constrained('accounts')
                    ->nullOnDelete()
                    ->comment('الحساب الدائن المباشر لمساهمات الشركة (حساب الالتزام/الهيئة)');
            }
        });

        // تعبئة تلقائية آمنة للحسابات المباشرة من account_mappings للقواعد القديمة إن وجدت
        if (Schema::hasTable('account_mappings')) {
            $mappingQuery = DB::table('account_mappings')->whereNull('branch_id');
            if (Schema::hasColumn('account_mappings', 'deleted_at')) {
                $mappingQuery->whereNull('deleted_at');
            }
            $accountIdByKey = $mappingQuery->pluck('account_id', 'key');

            if ($accountIdByKey->isNotEmpty()) {
                $rules = DB::table('salary_rules')
                    ->select('id', 'account_id', 'credit_account_id', 'account_mapping_key', 'credit_account_mapping_key')
                    ->get();

                foreach ($rules as $rule) {
                    $updates = [];

                    if ($rule->account_id === null && !empty($rule->account_mapping_key) && isset($accountIdByKey[$rule->account_mapping_key])) {
                        $updates['account_id'] = (int) $accountIdByKey[$rule->account_mapping_key];
                    }

                    if ($rule->credit_account_id === null && !empty($rule->credit_account_mapping_key) && isset($accountIdByKey[$rule->credit_account_mapping_key])) {
                        $updates['credit_account_id'] = (int) $accountIdByKey[$rule->credit_account_mapping_key];
                    }

                    if (!empty($updates)) {
                        DB::table('salary_rules')->where('id', $rule->id)->update($updates);
                    }
                }
            }
        }
    }

    /**
     * التراجع عن إضافة الربط المباشر بالحسابات
     */
    public function down(): void
    {
        Schema::table('salary_rules', function (Blueprint $table): void {
            if (Schema::hasColumn('salary_rules', 'credit_account_id')) {
                $table->dropForeign(['credit_account_id']);
                $table->dropColumn('credit_account_id');
            }

            if (Schema::hasColumn('salary_rules', 'account_id')) {
                $table->dropForeign(['account_id']);
                $table->dropColumn('account_id');
            }
        });
    }
};
