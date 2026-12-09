<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_visits', function (Blueprint $table): void {
            $table->id();
            $table->string('visit_code', 25)->unique();
            $table->foreignId('medical_center_id')
                ->constrained('clinic_centers')
                ->restrictOnDelete();
            $table->foreignId('clinic_shift_id')
                ->constrained('clinic_shifts')
                ->cascadeOnDelete();
            $table->foreignId('doctor_id')
                ->constrained('clinic_doctors')
                ->restrictOnDelete();
            $table->foreignId('patient_id')
                ->constrained('clinic_patients')
                ->restrictOnDelete();
            $table->foreignId('booked_by_account_id')
                ->nullable()
                ->constrained('clinic_patient_accounts')
                ->nullOnDelete();
            $table->foreignId('booked_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->date('visit_date');
            $table->string('booking_source', 20)->default('walk_in');
            $table->string('queue_number', 15);
            $table->decimal('sort_order', 12, 4)->default(0);
            $table->string('status', 25)->default('booked');
            $table->boolean('is_confirmed_by_patient')->default(false);
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('check_in_at')->nullable();
            $table->dateTime('entered_at')->nullable();
            $table->dateTime('exited_at')->nullable();
            $table->text('chief_complaint')->nullable();
            $table->text('diagnosis')->nullable();
            $table->text('doctor_notes')->nullable();
            $table->date('follow_up_date')->nullable();
            $table->string('cancelled_reason', 255)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['clinic_shift_id', 'status', 'sort_order'], 'clinic_visits_shift_queue_idx');
            $table->index(['patient_id', 'visit_date'], 'clinic_visits_patient_history_idx');
            $table->index(['medical_center_id', 'visit_date', 'status'], 'clinic_visits_center_date_idx');
            $table->index(['doctor_id', 'visit_date'], 'clinic_visits_doctor_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_visits');
    }
};