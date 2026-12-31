<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loy_offer_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('offer_id')->constrained('loy_offers')->cascadeOnDelete();
            $table->string('role', 10)->comment('target: مشمول بالتخفيض | buy: شرط الشراء | gift: الهدية');
            $table->foreignId('product_id')->nullable()->constrained('inventory_products')->restrictOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('inventory_categories')->restrictOnDelete();
            $table->foreignId('product_unit_id')->nullable()->comment('إن حُددت فلا تُحسب وحدة غيرها، وفارغ: كل الوحدات محولة إلى الأساسية')
                ->constrained('inventory_product_units')->restrictOnDelete();
            $table->decimal('quantity', 15, 4)->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loy_offer_items');
    }
};
