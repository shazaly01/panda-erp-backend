<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loy_offer_uses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('offer_id')->constrained('loy_offers')->restrictOnDelete();
            $table->foreignId('sales_invoice_id')->constrained('sales_invoices')->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained('loy_members')->restrictOnDelete();
            $table->foreignId('segment_id')->nullable()->constrained('loy_segments')->restrictOnDelete();
            $table->unsignedInteger('times')->default(1)->comment('عدد مرات الهدية في الفاتورة');
            $table->decimal('discount_amount', 15, 2);
            $table->decimal('sales_amount', 15, 2)->comment('مبيعات السطور المستفيدة بعد الخصم ودون ضريبة');
            $table->decimal('cost_amount', 15, 2)->comment('تكلفة السطور المستفيدة');
            $table->dateTime('used_at');
            $table->timestamps();
            $table->unique(['offer_id', 'sales_invoice_id']);
            $table->index(['offer_id', 'member_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loy_offer_uses');
    }
};
