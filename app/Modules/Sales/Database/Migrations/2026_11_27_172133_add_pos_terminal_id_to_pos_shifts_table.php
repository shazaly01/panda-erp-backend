<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ربط جدول الورديات بنقطة البيع مع فهرس مركب لتسريع قفل الورديات المفتوحة.
     */
    public function up(): void
    {
        Schema::table('pos_shifts', function (Blueprint $table): void {
            $table->foreignId('pos_terminal_id')
                ->nullable()
                ->after('user_id')
                ->constrained('pos_terminals')
                ->nullOnDelete();

            $table->index(['pos_terminal_id', 'status'], 'idx_pos_shifts_terminal_status');
        });
    }

    /**
     * التراجع عن تعديل جدول الورديات بأمان في MySQL.
     */
    public function down(): void
    {
        Schema::table('pos_shifts', function (Blueprint $table): void {
            $table->dropForeign(['pos_terminal_id']);
            $table->dropIndex('idx_pos_shifts_terminal_status');
            $table->dropColumn('pos_terminal_id');
        });
    }
};