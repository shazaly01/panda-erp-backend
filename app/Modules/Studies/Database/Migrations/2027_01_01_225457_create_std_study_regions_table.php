<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_study_regions', function (Blueprint $table): void {
            $table->foreignId('study_id')->constrained('std_studies')->cascadeOnDelete();
            $table->foreignId('region_id')->constrained('std_regions')->restrictOnDelete();
            $table->primary(['study_id', 'region_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_study_regions');
    }
};
