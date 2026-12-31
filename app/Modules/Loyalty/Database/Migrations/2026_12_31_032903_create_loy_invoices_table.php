<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loy_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_invoice_id')->unique()->constrained('sales_invoices')->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained('loy_members')->restrictOnDelete();

            // ما كان سارياً وقت البيع: تعديل الفاتورة لاحقاً يُحسب به لا بالإعداد الجديد
            $table->foreignId('segment_id')->nullable()->constrained('loy_segments')->restrictOnDelete();
            $table->foreignId('level_id')->nullable()->constrained('loy_levels')->restrictOnDelete();
            $table->decimal('multiplier', 6, 2)->default(1);
            $table->decimal('earn_amount', 15, 2);
            $table->decimal('earn_points', 10, 4);
            $table->decimal('point_value', 15, 4);
            $table->string('offer_code', 50)->nullable();
            $table->string('earn_blocked', 15)->nullable()->comment('سبب عدم الكسب: disabled | credit | daily_limit');

            $table->decimal('net_amount', 15, 2)->default(0)->comment('صافي البضاعة بعد الخصومات دون ضريبة وتوصيل وخدمة');
            $table->decimal('points_earned', 15, 4)->default(0);
            $table->decimal('points_redeemed', 15, 4)->default(0);
            $table->decimal('redeemed_amount', 15, 2)->default(0);

            $table->foreignId('cashier_id')->nullable()->comment('من حصّل الفاتورة')->constrained('users')->nullOnDelete();
            $table->dateTime('sold_at')->comment('وقت التحصيل، لا وقت فتح السلة أو الطاولة');
            $table->dateTime('voided_at')->nullable();
            $table->timestamps();
            $table->index(['member_id', 'sold_at']);
            $table->index(['cashier_id', 'sold_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loy_invoices');
    }
};
