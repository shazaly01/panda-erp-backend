<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_leads', function (Blueprint $table): void {
            $table->id();

            // يولّده الهاتف، فلا يتكرر الطلب إذا أُعيد إرساله بعد انقطاع الشبكة
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained('std_studies')->restrictOnDelete();
            $table->foreignId('size_id')->nullable()->constrained('std_study_sizes')->nullOnDelete();
            $table->string('size_name', 80)->nullable();
            $table->foreignId('region_id')->constrained('std_regions')->restrictOnDelete();
            $table->string('name', 100);
            $table->string('phone', 20)->index();
            $table->text('materials')->nullable();

            // متابعة الطلب والعمولة، والدفع كله خارج النظام
            $table->string('status', 20)->default('new')->index()->comment('new | connected | bought | commission_paid | cancelled');
            $table->string('fulfilment', 15)->default('referral')->comment('referral: توصيل بالمورد | direct_sale: بيع مباشر');
            $table->foreignId('supplier_id')->nullable()->constrained('partners')->nullOnDelete();
            $table->decimal('deal_amount', 18, 2)->nullable();
            $table->decimal('commission_amount', 18, 2)->nullable();
            $table->text('staff_notes')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_leads');
    }
};
