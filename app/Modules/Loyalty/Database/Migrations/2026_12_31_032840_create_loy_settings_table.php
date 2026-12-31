<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loy_settings', function (Blueprint $table): void {
            $table->id();

            // الكسب: كل earn_amount من صافي المشتريات يعطي earn_points نقطة قبل مضاعف المستوى
            $table->boolean('points_enabled')->default(true);
            $table->decimal('earn_amount', 15, 2)->default(1000);
            $table->decimal('earn_points', 10, 4)->default(1);
            $table->decimal('point_value', 15, 4)->default(10)->comment('قيمة النقطة بالعملة الأساسية');
            $table->boolean('earn_on_credit')->default(false)->comment('هل تكسب الفاتورة غير المسددة بالكامل نقاطاً');
            $table->unsignedSmallInteger('daily_earning_invoices')->nullable()->comment('أقصى فواتير تكسب نقاطاً للعضو في اليوم، وفارغ: بلا حد');
            $table->unsignedSmallInteger('expiry_months')->nullable()->comment('فارغ: النقاط لا تنتهي');

            // الصرف
            $table->decimal('max_redeem_percent', 5, 2)->default(50)->comment('أقصى نسبة تُدفع بالنقاط من الفاتورة');
            $table->decimal('min_redeem_points', 15, 4)->default(0);
            $table->string('approval_mode', 10)->default('always')->comment('always | above | never');
            $table->decimal('approval_above', 15, 2)->nullable()->comment('المبلغ الذي تلزم الموافقة فوقه');

            // المستويات
            $table->string('level_basis', 10)->default('amount')->comment('amount | visits');
            $table->unsignedSmallInteger('level_period_months')->nullable()->comment('فارغ: منذ الانضمام');

            $table->unsignedSmallInteger('transfer_min_days')->default(30)->comment('أقل مدة بين نقل العضو من شريحة وأخرى');
            $table->foreignId('cost_center_id')->nullable()->comment('مركز تكلفة مصروف الولاء')
                ->constrained('cost_centers')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loy_settings');
    }
};
