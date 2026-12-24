<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * مركز تكلفة المستودع (الفرع الذي يتبعه): مصدر مركز التكلفة الافتراضي لتسويات المخزون
     * (التالف، العجز، الزيادة) ولفواتير ومرتجعات الشراء المرتبطة بالمستودع، حتى تظهر في قائمة دخل الفرع.
     * اختياري: المستودعات القائمة تبقى بلا مركز فلا يتغير شيء على العملاء الحاليين.
     */
    public function up(): void
    {
        Schema::table('inventory_warehouses', function (Blueprint $table) {
            if (!Schema::hasColumn('inventory_warehouses', 'cost_center_id')) {
                $table->foreignId('cost_center_id')
                    ->nullable()
                    ->after('account_id')
                    ->constrained('cost_centers')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('inventory_warehouses', function (Blueprint $table) {
            if (Schema::hasColumn('inventory_warehouses', 'cost_center_id')) {
                $table->dropForeign(['cost_center_id']);
                $table->dropColumn('cost_center_id');
            }
        });
    }
};
