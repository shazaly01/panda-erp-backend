<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_doctors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->foreignId('specialty_id')->constrained('clinic_specialties')->restrictOnDelete();
            $table->string('license_number', 50)->nullable()->unique();
            $table->string('title', 100)->nullable();
            $table->text('bio')->nullable();
            $table->string('avatar_path', 255)->nullable();
            $table->unsignedSmallInteger('default_consultation_minutes')->default(15);
            $table->unsignedSmallInteger('return_consultation_minutes')->default(5);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['specialty_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_doctors');
    }
};