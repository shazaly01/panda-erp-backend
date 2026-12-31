<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loy_levels', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('color', 20)->nullable();
            $table->decimal('threshold', 15, 2)->default(0)->comment('أقل مشتريات أو زيارات للوصول إلى المستوى');
            $table->decimal('multiplier', 6, 2)->default(1)->comment('مضاعف النقاط المكتسبة');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loy_levels');
    }
};
