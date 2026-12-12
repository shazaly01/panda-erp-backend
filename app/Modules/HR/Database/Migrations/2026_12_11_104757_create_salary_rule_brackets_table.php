<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إنشاء جدول الشرائح المتدرجة لقواعد الرواتب (مثل شرائح ضريبة الدخل وحد الإعفاء الضريبي)
     */
    public function up(): void
    {
        Schema::create('salary_rule_brackets', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('salary_rule_id')
                ->constrained('salary_rules')
                ->cascadeOnDelete();

            $table->decimal('min_amount', 15, 2)
                ->default(0)
                ->comment('الحد الأدنى للشريحة (بداية الشريحة)');

            $table->decimal('max_amount', 15, 2)
                ->nullable()
                ->comment('الحد الأقصى للشريحة (فارغ يعني بلا سقف)');

            $table->decimal('rate', 8, 4)
                ->default(0)
                ->comment('النسبة المئوية المطبقة داخل هذه الشريحة (مثلاً 0 للإعفاء الضريبي)');

            $table->decimal('fixed_amount', 15, 2)
                ->default(0)
                ->comment('مبلغ ثابت اختياري يُضاف عند الوصول لهذه الشريحة');

            $table->unsignedInteger('sequence')
                ->default(1)
                ->comment('ترتيب تطبيق الشريحة');

            $table->softDeletes();
            $table->timestamps();

            $table->index(['salary_rule_id', 'sequence']);
        });
    }

    /**
     * التراجع عن إنشاء الجدول
     */
    public function down(): void
    {
        Schema::dropIfExists('salary_rule_brackets');
    }
};
