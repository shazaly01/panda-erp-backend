<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // كل الكميات بالوحدة الأساسية للصنف
        Schema::create('kit_shift_counts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shift_id')->constrained('kit_shifts')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('inventory_products')->restrictOnDelete();
            $table->decimal('opening_quantity', 15, 6)->default(0);
            $table->decimal('gap_quantity', 15, 6)->nullable()
                ->comment('فرق ظهر عند الاستلام بعد فترة بلا طباخ ولا يُحسب على أحد. فارغ: لم يُجرد عند الاستلام');
            $table->decimal('counted_quantity', 15, 6)->nullable()->comment('فارغ: لم تُجرد عند الإغلاق');
            $table->boolean('is_shared')->default(false)->comment('الفرق يخص أكثر من طباخ لأن المادة لم تُجرد بينهم');
            $table->decimal('unit_cost', 15, 6)->default(0);
            $table->timestamps();
            $table->unique(['shift_id', 'product_id'], 'kit_shift_product_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kit_shift_counts');
    }
};
