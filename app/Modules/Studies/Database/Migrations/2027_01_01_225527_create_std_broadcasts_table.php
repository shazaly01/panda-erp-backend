<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_broadcasts', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 100);
            $table->string('body', 300);
            $table->foreignId('study_id')->nullable()->constrained('std_studies')->nullOnDelete();
            $table->foreignId('region_id')->nullable()->constrained('std_regions')->nullOnDelete();
            $table->string('status', 10)->default('queued')->index()->comment('queued | sent');

            // آخر جهاز وصله الدور، فيُستأنف الإرسال منه إذا توقف
            $table->unsignedBigInteger('last_device_id')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_broadcasts');
    }
};
