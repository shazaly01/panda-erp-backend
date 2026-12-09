<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_doctor_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('medical_center_id')->constrained('clinic_centers')->cascadeOnDelete();
            $table->foreignId('doctor_id')->constrained('clinic_doctors')->cascadeOnDelete();
            $table->unsignedTinyInteger('day_of_week');
            $table->string('shift_label', 50)->nullable();
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedSmallInteger('max_bookings')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(
                ['medical_center_id', 'doctor_id', 'day_of_week', 'is_active'],
                'clinic_doc_sched_lookup_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_doctor_schedules');
    }
};