<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prj_supervisors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('prj_projects')->cascadeOnDelete();
            $table->string('party_type');
            $table->unsignedBigInteger('party_id');
            $table->decimal('share_percent', 5, 2)->comment('حصته من نصيب المشرفين، ومجموعها 100');
            $table->timestamps();
            $table->unique(['project_id', 'party_type', 'party_id'], 'prj_supervisor_party_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prj_supervisors');
    }
};
