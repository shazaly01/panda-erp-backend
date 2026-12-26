<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prj_settlement_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('settlement_id')->constrained('prj_settlements')->cascadeOnDelete();
            $table->string('party_type');
            $table->unsignedBigInteger('party_id');
            $table->decimal('share_percent', 5, 2);
            $table->decimal('amount', 18, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prj_settlement_lines');
    }
};
