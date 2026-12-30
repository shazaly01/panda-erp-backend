<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kit_sections', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->foreignId('cost_center_id')->constrained('cost_centers')->restrictOnDelete();
            $table->foreignId('expense_account_id')->comment('حساب المواد الخام الذي يُحمَّل عليه ما يُصرف للقسم')
                ->constrained('accounts')->restrictOnDelete();
            $table->decimal('tolerance_percent', 5, 2)->default(0)->comment('الفرق المسموح به من المستهلك قبل التنبيه');
            $table->boolean('show_expected')->default(false)->comment('إظهار الكمية المتوقعة أثناء الجرد');
            $table->boolean('is_active')->default(true)->index();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kit_sections');
    }
};
