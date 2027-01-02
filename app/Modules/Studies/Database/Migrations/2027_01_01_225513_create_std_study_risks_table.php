<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_study_risks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('study_id')->constrained('std_studies')->cascadeOnDelete();
            $table->string('title', 150);
            $table->text('impact')->comment('أثره');
            $table->text('prevention')->comment('كيف يتفاداه');
            $table->unsignedSmallInteger('sort_order')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_study_risks');
    }
};
