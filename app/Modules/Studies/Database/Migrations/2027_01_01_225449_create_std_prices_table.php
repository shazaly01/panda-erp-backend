<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_prices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('item_id')->constrained('std_items')->restrictOnDelete();

            // فارغ: سعر عام لكل الولايات
            $table->foreignId('region_id')->nullable()->constrained('std_regions')->restrictOnDelete();
            $table->string('type', 10)->comment('purchase: ما يدفعه صاحب المشروع | sale: ما يبيع به');
            $table->string('status', 10)->comment('confirmed: من مورد | trial: تجريبي بلا مصدر');
            $table->decimal('price', 18, 2);
            $table->date('price_date');
            $table->foreignId('supplier_id')->nullable()->constrained('partners')->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            // السعر الجديد سطر جديد، والساري أحدثها لكل بند ونوع وولاية
            $table->index(['item_id', 'type', 'region_id', 'price_date'], 'std_prices_current_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_prices');
    }
};
