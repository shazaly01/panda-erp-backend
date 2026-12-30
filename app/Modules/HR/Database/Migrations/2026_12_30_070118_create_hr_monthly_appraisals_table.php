<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * تقييم الموظف في الشهر: ما أدخله المدير (والمشرف إن كان تقييمه شهرياً)، ثم النتيجة الثابتة عند الإقفال
     */
    public function up(): void
    {
        Schema::create('hr_monthly_appraisals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->char('month', 7); // 2026-12

            $table->string('supervisor_grade', 20)->nullable();
            $table->string('supervisor_note', 255)->nullable();
            $table->foreignId('supervisor_rated_by')->nullable()->constrained('users')->nullOnDelete();

            $table->json('manager_grades')->nullable(); // [{point, grade}]
            $table->string('manager_note', 255)->nullable();
            $table->foreignId('manager_rated_by')->nullable()->constrained('users')->nullOnDelete();

            // النتيجة تُحسب حية حتى الإقفال، ثم تُحفظ كاملة فلا يغيّرها تعديل لاحق في الحضور أو الإعداد
            $table->decimal('total', 5, 2)->nullable();
            $table->json('result')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();

            $table->string('reopen_reason', 255)->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique(['employee_id', 'month']);
            $table->index('month');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_monthly_appraisals');
    }
};
