<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_tables', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pos_terminal_id')
                ->constrained('pos_terminals')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->string('name', 80);
            $table->string('code', 30)->nullable();
            $table->string('section', 80)->nullable();
            $table->unsignedSmallInteger('capacity')->default(4);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['pos_terminal_id', 'is_active', 'sort_order'], 'idx_pos_tables_terminal_active_sort');
            $table->index(['pos_terminal_id', 'section'], 'idx_pos_tables_terminal_section');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_tables');
    }
};
