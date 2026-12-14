<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_custodies', function (Blueprint $table) {
            $table->string('code', 50)->nullable()->unique()->after('id');
            $table->foreignId('category_id')
                ->nullable()
                ->after('code')
                ->constrained('hr_custody_categories')
                ->nullOnDelete();

            $table->unsignedBigInteger('employee_id')->nullable()->change();
            $table->date('received_date')->nullable()->change();

            $table->string('brand', 100)->nullable()->after('item_name');
            $table->string('model', 100)->nullable()->after('brand');
            $table->date('purchase_date')->nullable()->after('reference_number');

            $table->string('condition', 30)->default('good')->after('return_date');
            $table->string('status', 40)->default('available')->change();

            $table->string('source_type', 30)->default('manual')->after('estimated_value');
            $table->foreignId('purchase_issue_id')
                ->nullable()
                ->after('source_type')
                ->constrained('purchasing_issues')
                ->nullOnDelete();
            $table->foreignId('purchase_issue_item_id')
                ->nullable()
                ->after('purchase_issue_id')
                ->constrained('purchasing_issue_items')
                ->nullOnDelete();
            $table->foreignId('warehouse_id')
                ->nullable()
                ->after('purchase_issue_item_id')
                ->constrained('inventory_warehouses')
                ->nullOnDelete();
            $table->foreignId('product_id')
                ->nullable()
                ->after('warehouse_id')
                ->constrained('inventory_products')
                ->nullOnDelete();
            $table->foreignId('product_unit_id')
                ->nullable()
                ->after('product_id')
                ->constrained('inventory_product_units')
                ->nullOnDelete();
            $table->foreignId('stock_serial_id')
                ->nullable()
                ->after('product_unit_id')
                ->constrained('inventory_serials')
                ->nullOnDelete();

            $table->foreignId('created_by')
                ->nullable()
                ->after('notes')
                ->constrained('users')
                ->nullOnDelete();
            $table->foreignId('updated_by')
                ->nullable()
                ->after('created_by')
                ->constrained('users')
                ->nullOnDelete();

            $table->index('status');
            $table->index('source_type');
            $table->index('reference_number');
        });

        // ترحيل القيم القديمة إن وجدت لتوافق الحالات الجديدة
        DB::table('hr_custodies')
            ->where('status', 'with_employee')
            ->update(['status' => 'assigned']);

        DB::table('hr_custodies')
            ->where('status', 'returned')
            ->update(['status' => 'available']);
    }

    public function down(): void
    {
        Schema::table('hr_custodies', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropIndex(['source_type']);
            $table->dropIndex(['reference_number']);

            $table->dropConstrainedForeignId('category_id');
            $table->dropConstrainedForeignId('purchase_issue_id');
            $table->dropConstrainedForeignId('purchase_issue_item_id');
            $table->dropConstrainedForeignId('warehouse_id');
            $table->dropConstrainedForeignId('product_id');
            $table->dropConstrainedForeignId('product_unit_id');
            $table->dropConstrainedForeignId('stock_serial_id');
            $table->dropConstrainedForeignId('created_by');
            $table->dropConstrainedForeignId('updated_by');

            $table->dropColumn([
                'code',
                'brand',
                'model',
                'purchase_date',
                'condition',
                'source_type',
            ]);
        });
    }
};
