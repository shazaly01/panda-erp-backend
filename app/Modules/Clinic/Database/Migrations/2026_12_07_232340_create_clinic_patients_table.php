<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_patients', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_account_id')
                ->nullable()
                ->constrained('clinic_patient_accounts')
                ->nullOnDelete();
            $table->string('file_number', 30)->unique();
            $table->string('full_name', 150);
            $table->string('phone', 25)->nullable();
            $table->string('gender', 15);
            $table->date('birth_date')->nullable();
            $table->string('blood_type', 10)->nullable();
            $table->string('relation_type', 30)->default('self');
            $table->text('medical_alerts')->nullable();
            $table->text('chronic_diseases')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index('full_name');
            $table->index('phone');
            $table->index(['patient_account_id', 'relation_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_patients');
    }
};