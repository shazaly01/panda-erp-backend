<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * مركز تكلفة اختياري على إذن الصرف: تحديده يُحمّل تكلفة المواد عليه بقيد محاسبي،
     * وتركه فارغاً يُبقي الإذن حركة مخزنية فقط كما كان.
     */
    public function up(): void
    {
        Schema::table('purchasing_issues', function (Blueprint $table): void {
            if (! Schema::hasColumn('purchasing_issues', 'cost_center_id')) {
                $table->foreignId('cost_center_id')
                    ->nullable()
                    ->after('department_id')
                    ->constrained('cost_centers')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('purchasing_issues', 'journal_entry_id')) {
                $table->foreignId('journal_entry_id')
                    ->nullable()
                    ->after('total_cost')
                    ->constrained('journal_entries')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('purchasing_issues', function (Blueprint $table): void {
            if (Schema::hasColumn('purchasing_issues', 'journal_entry_id')) {
                $table->dropConstrainedForeignId('journal_entry_id');
            }

            if (Schema::hasColumn('purchasing_issues', 'cost_center_id')) {
                $table->dropConstrainedForeignId('cost_center_id');
            }
        });
    }
};
