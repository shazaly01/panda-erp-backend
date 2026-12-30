<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إعداد تقييم الأداء للمنشأة: صف واحد. الوزن صفر يعني أن الجزء مغلق.
     */
    public function up(): void
    {
        Schema::create('hr_appraisal_policies', function (Blueprint $table): void {
            $table->id();

            // الأوزان، ومجموعها 100 دائماً
            $table->unsignedTinyInteger('supervisor_weight')->default(40);
            $table->unsignedTinyInteger('system_weight')->default(40);
            $table->unsignedTinyInteger('manager_weight')->default(20);

            // متى يقيّم المشرف: daily (كل يوم) | monthly (آخر الشهر)
            $table->string('supervisor_frequency', 10)->default('daily');

            // النقاط التي يقيّمها المدير آخر الشهر (أسماء فقط، ووزنها متساوٍ)
            $table->json('manager_points')->nullable();

            // مم تتكون درجة النظام، وكم يُخصم منها
            $table->boolean('uses_attendance')->default(true);
            $table->boolean('uses_penalties')->default(true);
            $table->decimal('late_deduction', 5, 2)->default(1);     // يوم التأخير
            $table->decimal('absence_deduction', 5, 2)->default(4);  // يوم الغياب
            $table->decimal('warning_deduction', 5, 2)->default(2);  // الإنذار الشفهي أو الكتابي
            $table->decimal('penalty_deduction', 5, 2)->default(6);  // الخصم المالي أو الإيقاف

            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_appraisal_policies');
    }
};
