<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_patient_devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_account_id')
                ->constrained('clinic_patient_accounts')
                ->cascadeOnDelete();
            // معرّف جلسة الدخول، ليتوقف إرسال الإشعارات للجهاز عند تسجيل الخروج
            $table->unsignedBigInteger('access_token_id')->nullable()->index();
            $table->string('fcm_token', 512)->unique();
            $table->string('platform', 10);
            $table->string('app_version', 20)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_patient_devices');
    }
};
