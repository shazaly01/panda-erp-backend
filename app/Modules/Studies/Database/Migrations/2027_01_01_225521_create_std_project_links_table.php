<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_project_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('study_id')->constrained('std_studies')->restrictOnDelete();
            $table->foreignId('project_id')->unique()->constrained('prj_projects')->cascadeOnDelete();
            $table->foreignId('budget_id')->nullable()->constrained('budgets')->nullOnDelete();
            $table->json('snapshot')->comment('الدراسة بأسعار يوم بداية المشروع');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_project_links');
    }
};
