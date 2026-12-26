<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prj_settlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('prj_projects')->restrictOnDelete();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->restrictOnDelete();
            $table->string('status', 15)->default('approved')->index()->comment('approved | cancelled');
            $table->decimal('profit', 18, 2)->comment('ربح المشروع قبل نصيب المشرفين');
            $table->decimal('prior_adjustments', 18, 2)->default(0)->comment('فروق أرباح سنوات سبقت تسويتها');
            $table->json('prior_adjustment_details')->nullable();
            $table->decimal('loss_brought_forward', 18, 2)->default(0);
            $table->decimal('base_amount', 18, 2)->comment('ما تُحسب عليه النسبة بعد تغطية الخسارة السابقة');
            $table->decimal('supervisors_percent', 5, 2);
            $table->decimal('supervisors_amount', 18, 2);
            $table->decimal('loss_carried_forward', 18, 2)->default(0);
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('reversal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestamps();
            $table->index(['project_id', 'fiscal_year_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prj_settlements');
    }
};
