<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة مستودع اختياري لخصم مكونات الوصفات (BOM) لنقطة البيع (افتراضياً مستودع النقطة نفسه).
     */
    public function up(): void
    {
        Schema::table('pos_terminals', function (Blueprint $table): void {
            $table->foreignId('bom_warehouse_id')
                ->nullable()
                ->after('warehouse_id')
                ->constrained('inventory_warehouses')
                ->nullOnDelete()
                ->comment('مستودع اختياري لخصم المواد الأولية للوصفات (BOM)؛ null يعني نفس warehouse_id');
        });
    }

    /**
     * التراجع عن إضافة مستودع مكونات الوصفات.
     */
    public function down(): void
    {
        Schema::table('pos_terminals', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('bom_warehouse_id');
        });
    }
};
