<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_invoices', function (Blueprint $table): void {
            $table->foreignId('pos_table_id')
                ->nullable()
                ->after('shift_id')
                ->constrained('pos_tables')
                ->cascadeOnUpdate()
                ->nullOnDelete();

            $table->index(['pos_table_id', 'status'], 'idx_sales_invoices_table_status');
        });
    }

    public function down(): void
    {
        Schema::table('sales_invoices', function (Blueprint $table): void {
            $table->dropForeign(['pos_table_id']);
            $table->dropIndex('idx_sales_invoices_table_status');
            $table->dropColumn('pos_table_id');
        });
    }
};
