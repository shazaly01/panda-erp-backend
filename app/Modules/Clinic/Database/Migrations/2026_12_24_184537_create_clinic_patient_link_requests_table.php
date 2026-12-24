<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_patient_link_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_account_id')
                ->constrained('clinic_patient_accounts')
                ->cascadeOnDelete();
            $table->foreignId('patient_id')
                ->constrained('clinic_patients')
                ->cascadeOnDelete();
            $table->string('status', 15)->default('pending');
            $table->foreignId('reviewed_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique(['patient_account_id', 'patient_id'], 'clinic_link_account_patient_uq');
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_patient_link_requests');
    }
};
