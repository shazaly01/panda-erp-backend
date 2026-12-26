<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shr_distribution_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('distribution_id')->constrained('shr_distributions')->cascadeOnDelete();
            $table->string('name');
            $table->string('type', 20)->comment('legal_reserve | general_reserve | fund');
            $table->decimal('percent', 5, 2)->nullable();
            $table->decimal('amount', 18, 2);
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shr_distribution_lines');
    }
};
