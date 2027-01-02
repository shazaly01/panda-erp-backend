<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_studies', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('summary', 300)->nullable();
            $table->text('description')->nullable();
            $table->string('image_path')->nullable();
            $table->string('status', 15)->default('draft')->index()->comment('draft | coming_soon | published');

            // الدورة: من بداية الإنتاج حتى بيعه، والتجهيز يسبق أول دورة وحدها
            $table->string('cycle_name', 30)->default('دورة')->comment('دورة | موسم | شهر');
            $table->unsignedSmallInteger('cycle_days')->nullable();
            $table->unsignedSmallInteger('setup_days')->default(0);
            $table->decimal('reserve_percent', 5, 2)->default(10)->comment('احتياطي فوق التأسيس والتشغيل');
            $table->string('reviewed_by_name', 150)->nullable()->comment('المختص الذي راجع الدراسة');
            $table->date('reviewed_at')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_studies');
    }
};
