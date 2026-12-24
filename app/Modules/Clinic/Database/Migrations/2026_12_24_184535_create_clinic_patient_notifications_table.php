<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_patient_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_account_id')
                ->constrained('clinic_patient_accounts')
                ->cascadeOnDelete();
            $table->foreignId('visit_id')
                ->nullable()
                ->constrained('clinic_visits')
                ->cascadeOnDelete();
            $table->string('type', 30);
            // يمنع تكرار نفس الإشعار لنفس الحدث
            $table->string('dedupe_key', 100)->unique();
            $table->string('status', 15)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['patient_account_id', 'created_at'], 'clinic_notif_account_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_patient_notifications');
    }
};
