<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إنشاء جدول البنود المتكررة المخصصة على مستوى العقد (مثل اشتراك الجمعية أو صندوق دعم العاملين أو بدل خاص للموظف)
     */
    public function up(): void
    {
        Schema::create('hr_contract_salary_rules', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('contract_id')
                ->constrained('contracts')
                ->cascadeOnDelete();

            $table->foreignId('salary_rule_id')
                ->constrained('salary_rules')
                ->cascadeOnDelete();

            $table->decimal('value', 15, 4)
                ->default(0)
                ->comment('المبلغ الثابت أو النسبة المئوية المخصصة لهذا العقد');

            $table->date('start_date')
                ->nullable()
                ->comment('تاريخ بداية سريان البند (فارغ يعني طوال مدة العقد)');

            $table->date('end_date')
                ->nullable()
                ->comment('تاريخ نهاية سريان البند (فارغ يعني مستمر)');

            $table->boolean('is_active')
                ->default(true);

            $table->string('notes', 255)
                ->nullable();

            $table->softDeletes();
            $table->timestamps();

            $table->index(['contract_id', 'salary_rule_id', 'is_active'], 'hr_contract_rules_lookup_idx');
        });
    }

    /**
     * التراجع عن إنشاء الجدول
     */
    public function down(): void
    {
        Schema::dropIfExists('hr_contract_salary_rules');
    }
};
