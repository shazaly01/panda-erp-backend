<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shr_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('member_id')->constrained('shr_members')->restrictOnDelete();
            $table->string('type', 20)->comment('opening | issue | transfer_in | transfer_out | withdrawal');
            $table->integer('shares')->comment('موجب للزيادة وسالب للنقص، ورصيد العضو مجموعها');
            $table->decimal('unit_value', 18, 2)->comment('المدفوع فعلاً في السهم');
            $table->date('effective_date');
            $table->date('counts_from')->comment('أول شهر كامل يدخل في احتساب الأرباح');
            $table->foreignId('subscription_id')->nullable()->constrained('shr_subscriptions')->restrictOnDelete();
            $table->unsignedBigInteger('request_id')->nullable()->index();
            $table->foreignId('voucher_id')->nullable()->constrained('vouchers')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['member_id', 'counts_from']);
            $table->index(['member_id', 'effective_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shr_movements');
    }
};
