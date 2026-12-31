<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loy_offer_segments', function (Blueprint $table): void {
            $table->foreignId('offer_id')->constrained('loy_offers')->cascadeOnDelete();
            $table->foreignId('segment_id')->constrained('loy_segments')->restrictOnDelete();
            $table->primary(['offer_id', 'segment_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loy_offer_segments');
    }
};
