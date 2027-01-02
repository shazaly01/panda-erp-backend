<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_devices', function (Blueprint $table): void {
            $table->id();
            $table->string('fcm_token', 512)->unique();
            $table->string('platform', 10);
            $table->string('app_version', 20)->nullable();
            $table->foreignId('region_id')->nullable()->constrained('std_regions')->nullOnDelete();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_devices');
    }
};
