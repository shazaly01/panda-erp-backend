<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('default_pos_terminal_id')
                ->nullable()
                ->after('default_bank_account_id')
                ->constrained('pos_terminals')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (Schema::hasColumn('users', 'default_pos_terminal_id')) {
                $table->dropConstrainedForeignId('default_pos_terminal_id');
            }
        });
    }
};