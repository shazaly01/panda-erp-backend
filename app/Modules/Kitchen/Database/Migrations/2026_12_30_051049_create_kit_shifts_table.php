<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kit_shifts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('section_id')->constrained('kit_sections')->restrictOnDelete();
            $table->foreignId('cook_id')->constrained('kit_cooks')->restrictOnDelete();
            $table->foreignId('previous_shift_id')->nullable()->constrained('kit_shifts')->nullOnDelete();
            $table->dateTime('opened_at');
            $table->dateTime('closed_at')->nullable();
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['section_id', 'closed_at']);
            $table->index(['section_id', 'opened_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kit_shifts');
    }
};
