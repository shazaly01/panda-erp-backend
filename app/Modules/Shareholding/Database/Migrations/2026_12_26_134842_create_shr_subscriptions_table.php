<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shr_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 30)->unique();
            $table->foreignId('member_id')->constrained('shr_members')->restrictOnDelete();
            $table->foreignId('share_terms_id')->nullable()->constrained('shr_share_terms')->restrictOnDelete();
            $table->date('date');

            // السعر والرسوم مثبّتان يوم الاشتراك ولا يتأثران بأي قرار لاحق
            // عدد أسهم صفر = رسوم دخول مستحقة على عضو استلم أسهمه بالتنازل
            $table->unsignedInteger('shares_count');
            $table->decimal('share_value', 18, 2);
            $table->decimal('entry_fee', 18, 2)->default(0);

            // تُحتسب دائماً من سندات القبض المرحّلة
            $table->decimal('shares_paid', 18, 2)->default(0);
            $table->decimal('fee_paid', 18, 2)->default(0);

            $table->string('status', 15)->default('open')->index()->comment('open | completed | cancelled');
            $table->decimal('opening_paid', 18, 2)->default(0)->comment('المدفوع قبل استخدام النظام (رصيد افتتاحي)');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['member_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shr_subscriptions');
    }
};
