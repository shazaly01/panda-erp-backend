<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * تقييم المشرف اليومي: درجة واحدة لكل موظف في اليوم
     */
    public function up(): void
    {
        Schema::create('hr_daily_ratings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('date');

            // التقدير لا الدرجة: تغيير الوزن لاحقاً لا يفسد ما سُجل
            $table->string('grade', 20);
            $table->string('note', 255)->nullable();

            $table->foreignId('rated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'date']);
            $table->index('date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_daily_ratings');
    }
};
