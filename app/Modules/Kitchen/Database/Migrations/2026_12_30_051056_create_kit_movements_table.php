<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kit_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('section_id')->constrained('kit_sections')->restrictOnDelete();
            $table->foreignId('shift_id')->nullable()->comment('فارغ: لا طباخ مستلم، وتُلحق بأول وردية تُفتح')
                ->constrained('kit_shifts')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('inventory_products')->restrictOnDelete();
            $table->string('type', 15)->comment('issue | sale | waste | hospitality | return');
            $table->decimal('quantity', 15, 6)->comment('بالوحدة الأساسية: موجبة لما دخل القسم وسالبة لما خرج');
            $table->decimal('unit_cost', 15, 6)->default(0);
            $table->foreignId('sold_product_id')->nullable()->comment('الصنف المباع الذي استهلك المادة')
                ->constrained('inventory_products')->restrictOnDelete();
            $table->decimal('sold_quantity', 15, 6)->default(0)->comment('كمية الصنف المباع، على أول سطر من مكوناته فقط');
            $table->boolean('is_unattended')->default(false)->comment('بيع تم دون طباخ مستلم');
            $table->nullableMorphs('reference');
            $table->foreignId('warehouse_id')->nullable()->comment('المخزن الذي أُرجعت إليه المادة')
                ->constrained('inventory_warehouses')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->comment('قيد الإرجاع للمخزن فقط')
                ->constrained('journal_entries')->nullOnDelete();
            $table->dateTime('happened_at');
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['shift_id', 'product_id']);
            $table->index(['section_id', 'type', 'happened_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kit_movements');
    }
};
