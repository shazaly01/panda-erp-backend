<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * مركز تكلفة فاتورة الشراء: يُحمَّل عليه ما يمس قائمة الدخل من الفاتورة (المشتريات كمصروف مباشر،
     * تكاليف الشحن، الخصم المكتسب). اختياري؛ عند غيابه يُؤخذ مركز تكلفة مستودع الفاتورة.
     */
    public function up(): void
    {
        Schema::table('purchasing_bills', function (Blueprint $table) {
            if (!Schema::hasColumn('purchasing_bills', 'cost_center_id')) {
                $table->foreignId('cost_center_id')
                    ->nullable()
                    ->after('warehouse_id')
                    ->constrained('cost_centers')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('purchasing_bills', function (Blueprint $table) {
            if (Schema::hasColumn('purchasing_bills', 'cost_center_id')) {
                $table->dropForeign(['cost_center_id']);
                $table->dropColumn('cost_center_id');
            }
        });
    }
};
