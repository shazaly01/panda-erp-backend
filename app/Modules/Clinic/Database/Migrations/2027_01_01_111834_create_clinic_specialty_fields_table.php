<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** أسئلة كرت التخصص: ما يسأله الاستقبال قبل الدخول وما يملؤه الطبيب. */
    public function up(): void
    {
        Schema::create('clinic_specialty_fields', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('specialty_id')->constrained('clinic_specialties')->cascadeOnDelete();
            $table->string('label', 100);
            $table->string('english_label', 100)->nullable();
            $table->string('type', 20);
            $table->string('filled_by', 20)->default('reception');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['specialty_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_specialty_fields');
    }
};
