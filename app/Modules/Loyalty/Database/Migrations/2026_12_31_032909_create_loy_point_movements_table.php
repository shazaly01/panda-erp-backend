<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loy_point_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('member_id')->constrained('loy_members')->restrictOnDelete();
            $table->string('type', 10)->comment('earn | redeem | expire | adjust');
            $table->decimal('points', 15, 4)->comment('موجبة لما أُضيف وسالبة لما خرج');
            $table->foreignId('sales_invoice_id')->nullable()->constrained('sales_invoices')->restrictOnDelete();
            $table->string('reason', 500)->nullable();
            $table->dateTime('happened_at')->comment('تاريخ البيع، ومنه تُحسب مدة الصلاحية حتى عند تعديل الفاتورة لاحقاً');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['member_id', 'type', 'happened_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loy_point_movements');
    }
};
