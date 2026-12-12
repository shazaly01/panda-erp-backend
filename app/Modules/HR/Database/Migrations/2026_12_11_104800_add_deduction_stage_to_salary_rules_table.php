<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة مرحلة تطبيق الاستقطاع على قواعد الرواتب (قبل الصافي أو بعد الصافي)
     */
    public function up(): void
    {
        if (!Schema::hasColumn('salary_rules', 'deduction_stage')) {
            Schema::table('salary_rules', function (Blueprint $table): void {
                $table->string('deduction_stage', 30)
                    ->default('pre_net')
                    ->after('category')
                    ->index()
                    ->comment('مرحلة الاستقطاع: pre_net (قانوني قبل الصافي كالضريبة والتأمين) أو post_net (بعد الصافي كالسلف والجمعية والصندوق)');
            });
        }
    }

    /**
     * التراجع عن التعديل
     */
    public function down(): void
    {
        if (Schema::hasColumn('salary_rules', 'deduction_stage')) {
            Schema::table('salary_rules', function (Blueprint $table): void {
                $table->dropIndex(['deduction_stage']);
                $table->dropColumn('deduction_stage');
            });
        }
    }
};
