<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_study_scenarios', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('study_id')->constrained('std_studies')->cascadeOnDelete();
            $table->string('type', 10)->comment('good | expected | bad | disaster');
            $table->decimal('output_loss_percent', 5, 2)->default(0)->comment('ما يُفقد من الإنتاج');
            $table->decimal('sale_price_percent', 6, 2)->default(0)->comment('تغير سعر البيع، والسالب انخفاض');
            $table->decimal('cost_percent', 6, 2)->default(0)->comment('تغير تكلفة التشغيل');
            $table->string('note', 300)->nullable()->comment('ما الذي يحدث في هذا الاحتمال');
            $table->unique(['study_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_study_scenarios');
    }
};
