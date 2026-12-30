<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kit_section_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('section_id')->constrained('kit_sections')->cascadeOnDelete();
            $table->string('role', 10)->comment('sell: ما يحضّره القسم | count: مادة مهمة تُجرد في كل تسليم');
            $table->foreignId('category_id')->nullable()->constrained('inventory_categories')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('inventory_products')->cascadeOnDelete();
            $table->foreignId('product_unit_id')->nullable()->comment('الوحدة التي تُجرد بها المادة')
                ->constrained('inventory_product_units')->nullOnDelete();
            $table->timestamps();
            $table->unique(['section_id', 'role', 'category_id'], 'kit_section_category_uq');
            $table->unique(['section_id', 'role', 'product_id'], 'kit_section_product_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kit_section_items');
    }
};
