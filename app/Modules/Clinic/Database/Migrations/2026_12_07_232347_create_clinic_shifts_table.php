<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_shifts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('medical_center_id')
                ->constrained('clinic_centers')
                ->cascadeOnDelete();
            $table->foreignId('doctor_id')
                ->constrained('clinic_doctors')
                ->cascadeOnDelete();
            $table->foreignId('schedule_id')
                ->nullable()
                ->constrained('clinic_doctor_schedules')
                ->nullOnDelete();
            $table->date('shift_date');
            $table->string('shift_label', 50)->nullable();
            $table->time('scheduled_start_time')->nullable();
            $table->time('scheduled_end_time')->nullable();
            $table->string('status', 25)->default('scheduled');
            $table->dateTime('actual_start_time')->nullable();
            $table->dateTime('actual_end_time')->nullable();
            $table->foreignId('opened_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->foreignId('closed_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['medical_center_id', 'doctor_id', 'shift_date'], 'clinic_shifts_center_doc_date_idx');
            $table->index(['shift_date', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_shifts');
    }
};