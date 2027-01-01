<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** إجابات كرت الزيارة. السؤال يُحذف ناعماً، فتبقى إجاباته القديمة مقروءة. */
    public function up(): void
    {
        Schema::create('clinic_visit_answers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('visit_id')->constrained('clinic_visits')->cascadeOnDelete();
            $table->foreignId('specialty_field_id')->constrained('clinic_specialty_fields')->restrictOnDelete();
            $table->json('value');
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['visit_id', 'specialty_field_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_visit_answers');
    }
};
