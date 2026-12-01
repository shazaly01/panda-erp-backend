<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة أعلام صلاحية البيع والشراء لجدول الأصناف وتهيئة السجلات القائمة.
     */
    public function up(): void
    {
        Schema::table('inventory_products', function (Blueprint $table): void {
            $table->boolean('can_be_sold')
                ->default(true)
                ->after('is_active')
                ->comment('يحدد ما إذا كان الصنف متاحاً للبيع المباشر في الفواتير ونقاط البيع');

            $table->boolean('can_be_purchased')
                ->default(true)
                ->after('can_be_sold')
                ->comment('يحدد ما إذا كان الصنف متاحاً للشراء من الموردين');

            $table->index(['is_active', 'can_be_sold'], 'idx_inventory_products_active_sellable');
        });

        // تهيئة الأصناف المسجلة مسبقاً بما يتوافق مع طبيعتها التشغيلية
        DB::table('inventory_products')
            ->where('type', 'raw_material')
            ->update(['can_be_sold' => false]);

        DB::table('inventory_products')
            ->where('type', 'composite')
            ->update(['can_be_purchased' => false]);
    }

    /**
     * التراجع عن التعديل وحذف الفهرس والأعمدة المضافة.
     */
    public function down(): void
    {
        Schema::table('inventory_products', function (Blueprint $table): void {
            $table->dropIndex('idx_inventory_products_active_sellable');
            $table->dropColumn(['can_be_sold', 'can_be_purchased']);
        });
    }
};