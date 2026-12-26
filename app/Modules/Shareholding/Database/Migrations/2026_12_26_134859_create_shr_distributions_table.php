<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shr_distributions', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 30)->unique();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->restrictOnDelete();
            $table->foreignId('policy_id')->constrained('shr_surplus_policies')->restrictOnDelete();
            $table->string('status', 15)->default('draft')->index()->comment('draft | approved | cancelled');

            // أرقام مثبّتة لا تتغير بعد الاعتماد
            $table->decimal('net_profit', 18, 2);
            $table->decimal('prior_adjustments', 18, 2)->default(0)->comment('فروق سنوات سبق توزيعها');
            $table->json('prior_adjustment_details')->nullable();
            $table->decimal('deficit_brought_forward', 18, 2)->default(0);
            $table->decimal('surplus', 18, 2)->default(0);
            $table->decimal('members_amount', 18, 2)->default(0);
            $table->decimal('total_share_months', 18, 0)->default(0);
            $table->decimal('deficit_carried_forward', 18, 2)->default(0);

            $table->string('decision_ref', 100)->nullable();
            $table->date('decision_date')->nullable();
            $table->date('entry_date')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('reversal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['fiscal_year_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shr_distributions');
    }
};
