<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_medical_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_id')
                ->constrained('clinic_patients')
                ->cascadeOnDelete();
            $table->foreignId('visit_id')
                ->nullable()
                ->constrained('clinic_visits')
                ->nullOnDelete();
            $table->foreignId('medical_center_id')
                ->nullable()
                ->constrained('clinic_centers')
                ->nullOnDelete();
            $table->foreignId('doctor_id')
                ->nullable()
                ->constrained('clinic_doctors')
                ->nullOnDelete();
            $table->string('category', 25);
            $table->string('title', 150)->nullable();
            $table->date('record_date');
            $table->string('file_path', 255);
            $table->string('disk', 20)->default('private');
            $table->string('mime_type', 100)->nullable();
            $table->unsignedInteger('file_size')->nullable();
            $table->string('uploader_role', 20);
            $table->foreignId('uploaded_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->foreignId('uploaded_by_account_id')
                ->nullable()
                ->constrained('clinic_patient_accounts')
                ->nullOnDelete();
            $table->string('verification_status', 20)->default('approved');
            $table->foreignId('verified_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->dateTime('verified_at')->nullable();
            $table->text('quick_notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['patient_id', 'category', 'record_date'], 'clinic_records_patient_cat_date_idx');
            $table->index(['visit_id', 'category'], 'clinic_records_visit_cat_idx');
            $table->index(['patient_id', 'verification_status'], 'clinic_records_patient_verify_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_medical_records');
    }
};