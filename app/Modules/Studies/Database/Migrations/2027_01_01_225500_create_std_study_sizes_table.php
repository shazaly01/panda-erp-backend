<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_study_sizes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('study_id')->constrained('std_studies')->cascadeOnDelete();
            $table->string('name', 80)->comment('مثال: 500 كتكوت');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_study_sizes');
    }
};
