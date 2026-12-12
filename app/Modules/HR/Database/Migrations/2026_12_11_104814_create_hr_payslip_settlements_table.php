<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إنشاء جدول تسويات متأخرات القسائم (FIFO) لتتبع الفائض المصروف من مسير لاحق على قسائم سابقة وعكسه بأمان عند التراجع
     */
    public function up(): void
    {
        Schema::create('hr_payslip_settlements', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('source_batch_id')
                ->constrained('payroll_batches')
                ->cascadeOnDelete()
                ->comment('المسير اللاحق الذي قام بصرف الفائض لتسوية المتأخرات');

            $table->foreignId('target_payslip_id')
                ->constrained('payslips')
                ->cascadeOnDelete()
                ->comment('القسيمة السابقة التي تم تخفيض رصيدها المتبقي');

            $table->foreignId('employee_id')
                ->constrained('employees')
                ->cascadeOnDelete();

            $table->decimal('amount', 15, 2)
                ->comment('المبلغ المسوّى من رصيد القسيمة السابقة');

            $table->softDeletes();
            $table->timestamps();

            $table->index(['source_batch_id', 'employee_id'], 'hr_payslip_settlements_batch_emp_idx');
            $table->index('target_payslip_id', 'hr_payslip_settlements_target_idx');
        });
    }

    /**
     * التراجع عن إنشاء الجدول
     */
    public function down(): void
    {
        Schema::dropIfExists('hr_payslip_settlements');
    }
};
