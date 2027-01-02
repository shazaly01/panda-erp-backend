<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_study_quantities', function (Blueprint $table): void {
            $table->foreignId('size_id')->constrained('std_study_sizes')->cascadeOnDelete();
            $table->foreignId('study_item_id')->constrained('std_study_items')->cascadeOnDelete();
            $table->decimal('quantity', 14, 3);
            $table->primary(['size_id', 'study_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_study_quantities');
    }
};
