<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ربط المدخلات الشهرية المتغيرة بقاعدة راتب محددة (اختيارياً) لتوجيه كل استقطاع/بدل لحسابه المحاسبي المستقل
     */
    public function up(): void
    {
        if (!Schema::hasColumn('hr_payroll_inputs', 'salary_rule_id')) {
            Schema::table('hr_payroll_inputs', function (Blueprint $table): void {
                $table->foreignId('salary_rule_id')
                    ->nullable()
                    ->after('employee_id')
                    ->constrained('salary_rules')
                    ->nullOnDelete()
                    ->comment('قاعدة الراتب المرتبطة بهذا المدخل المتغير (مثل الكشوفات أو أي بدل/استقطاع مخصص)');
            });
        }
    }

    /**
     * التراجع عن التعديل
     */
    public function down(): void
    {
        if (Schema::hasColumn('hr_payroll_inputs', 'salary_rule_id')) {
            Schema::table('hr_payroll_inputs', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('salary_rule_id');
            });
        }
    }
};
