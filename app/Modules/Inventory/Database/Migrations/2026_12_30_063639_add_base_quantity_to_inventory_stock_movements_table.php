<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * الكمية التي أثرت فعلاً في الرصيد، محفوظة مع الحركة حتى لا تتغير بتغيير معامل الوحدة لاحقاً.
     */
    public function up(): void
    {
        Schema::table('inventory_stock_movements', function (Blueprint $table) {
            $table->decimal('base_quantity', 15, 4)->default(0)->after('quantity')->comment('الكمية بالوحدة الأساسية كما أثرت في الرصيد');
        });

        DB::table('inventory_stock_movements')->update([
            'base_quantity' => DB::raw('ROUND(quantity * COALESCE((
                SELECT CASE WHEN units.conversion_factor > 0 THEN units.conversion_factor ELSE 1 END
                FROM inventory_product_units units
                WHERE units.id = inventory_stock_movements.product_unit_id
            ), 1), 4)'),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inventory_stock_movements', function (Blueprint $table) {
            $table->dropColumn('base_quantity');
        });
    }
};
