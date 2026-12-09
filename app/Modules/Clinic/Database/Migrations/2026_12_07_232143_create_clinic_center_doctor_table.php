<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_center_doctor', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('medical_center_id')->constrained('clinic_centers')->cascadeOnDelete();
            $table->foreignId('doctor_id')->constrained('clinic_doctors')->cascadeOnDelete();
            $table->string('room_number', 30)->nullable();
            $table->unsignedSmallInteger('consultation_minutes')->nullable();
            $table->unsignedSmallInteger('max_daily_bookings')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['medical_center_id', 'doctor_id']);
            $table->index(['doctor_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_center_doctor');
    }
};