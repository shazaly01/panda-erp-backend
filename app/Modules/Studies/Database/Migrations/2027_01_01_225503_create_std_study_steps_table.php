<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_study_steps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('study_id')->constrained('std_studies')->cascadeOnDelete();
            $table->string('title', 150);
            $table->text('details')->nullable();
            $table->string('phase', 15)->comment('setup: التأسيس | running: التشغيل | marketing: التسويق والبيع');
            $table->unsignedSmallInteger('start_day')->comment('من يوم بداية الخطة، وأولها 1');
            $table->unsignedSmallInteger('duration_days')->default(1);
            $table->unsignedSmallInteger('sort_order')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_study_steps');
    }
};
