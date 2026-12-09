<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_patient_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('full_name', 150);
            $table->string('phone', 25)->unique();
            $table->string('password');
            $table->timestamp('phone_verified_at')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamp('last_login_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'phone']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_patient_accounts');
    }
};