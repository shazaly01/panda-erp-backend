<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * تشغيل الهجرة لإضافة عمود نسبة الربح المستهدفة لأسعار المنتجات
     */
    public function up(): void
    {
        Schema::table('inventory_product_prices', function (Blueprint $table) {
            $table->decimal('profit_margin', 8, 4)
                ->nullable()
                ->after('price')
                ->comment('نسبة هامش الربح المستهدفة (%) لتثبيتها عند تحديث التكلفة أو السعر');
        });
    }

    /**
     * التراجع عن الهجرة
     */
    public function down(): void
    {
        Schema::table('inventory_product_prices', function (Blueprint $table) {
            $table->dropColumn('profit_margin');
        });
    }
};