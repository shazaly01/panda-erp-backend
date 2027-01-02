<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_study_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('study_id')->constrained('std_studies')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('std_items')->restrictOnDelete();
            $table->string('section', 10)->comment('setup: تأسيس مرة واحدة | running: تشغيل كل دورة | output: إنتاج يُباع');

            // ميزانية الخطوة مجموع بنودها، فلا تختلف عن تكلفة الدراسة
            $table->foreignId('step_id')->nullable()->constrained('std_study_steps')->nullOnDelete();
            $table->decimal('upfront_percent', 5, 2)->default(100)->comment('ما يُدفع من بند التشغيل قبل أول بيع');
            $table->string('note', 255)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_study_items');
    }
};
