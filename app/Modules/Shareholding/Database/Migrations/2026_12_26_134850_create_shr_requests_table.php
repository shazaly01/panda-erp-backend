<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shr_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 30)->unique();
            $table->string('type', 15)->comment('transfer | resignation | death | expulsion');
            $table->foreignId('member_id')->constrained('shr_members')->restrictOnDelete();
            $table->foreignId('to_member_id')->nullable()->constrained('shr_members')->restrictOnDelete();
            $table->unsignedInteger('shares_count')->nullable()->comment('للتنازل فقط');
            $table->date('request_date');
            $table->text('reason')->nullable();

            $table->string('status', 15)->default('pending')->index()->comment('pending | approved | settled | rejected | cancelled');
            $table->date('decision_due_date')->nullable()->comment('آخر موعد لبت المجلس في الاستقالة');
            $table->string('decision_ref', 100)->nullable();
            $table->date('decision_date')->nullable();
            $table->text('decision_notes')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();

            // تسوية قيمة الأسهم عند فقد العضوية
            $table->date('effective_date')->nullable();
            $table->decimal('paid_value', 18, 2)->nullable()->comment('ما دفعه العضو في أسهمه، وهو الحد الأعلى للرد');
            $table->decimal('settlement_amount', 18, 2)->nullable();
            $table->date('settlement_due_date')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['member_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shr_requests');
    }
};
