<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** خيارات القوائم: الشكاوى والتشخيصات لكل تخصص، وخيارات أسئلة الكرت، والأمراض المزمنة والحساسية للجميع (دون تخصص). */
    public function up(): void
    {
        Schema::create('clinic_medical_terms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('specialty_id')->nullable()->constrained('clinic_specialties')->cascadeOnDelete();
            $table->foreignId('specialty_field_id')->nullable()->constrained('clinic_specialty_fields')->cascadeOnDelete();
            $table->string('category', 20);
            $table->string('name', 150);
            $table->string('keywords', 255)->nullable();
            $table->boolean('has_side')->default(false);
            $table->unsignedInteger('usage_count')->default(0);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['specialty_id', 'category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_medical_terms');
    }
};
