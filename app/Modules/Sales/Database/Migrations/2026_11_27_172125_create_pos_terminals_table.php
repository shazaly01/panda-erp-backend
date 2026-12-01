<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إنشاء جدول نقاط البيع وأجهزة الكاشير لربط المخازن ومراكز التكلفة والكتالوج.
     */
    public function up(): void
    {
        Schema::create('pos_terminals', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->nullable()->index();
            $table->string('name', 150);
            $table->unsignedBigInteger('branch_id')->nullable()->index();

            // الربط المخزني والمحاسبي والمالي لنقطة البيع
            $table->foreignId('warehouse_id')
                ->constrained('inventory_warehouses')
                ->restrictOnDelete();

            $table->foreignId('cost_center_id')
                ->nullable()
                ->constrained('cost_centers')
                ->nullOnDelete();

            $table->foreignId('price_list_id')
                ->nullable()
                ->constrained('inventory_price_lists')
                ->nullOnDelete();

            $table->foreignId('box_id')
                ->nullable()
                ->constrained('boxes')
                ->nullOnDelete();

            $table->foreignId('bank_account_id')
                ->nullable()
                ->constrained('bank_accounts')
                ->nullOnDelete();

            $table->foreignId('default_partner_id')
                ->nullable()
                ->constrained('partners')
                ->nullOnDelete();

            // قالب الواجهة والعزل الذكي للتصنيفات والمستخدمين
            $table->string('ui_mode', 30)
                ->default('retail_barcode')
                ->comment('قالب تشغيل الكاشير: retail_barcode | touch_menu');

            $table->json('allowed_category_ids')
                ->nullable()
                ->comment('معرفات التصنيفات المسموح بظهورها في هذه النقطة؛ null يعني جميع الأصناف القابلة للبيع');

            $table->json('allowed_user_ids')
                ->nullable()
                ->comment('معرفات المستخدمين المصرح لهم بفتح وردية على هذه النقطة؛ null يعني متاحة للجميع');

            $table->json('settings')
                ->nullable()
                ->comment('إعدادات إضافية اختيارية للواجهة والتشغيل مثل الطاولات ونوع الطلب والطباعة');

            $table->boolean('is_active')->default(true)->index();

            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * التراجع عن إنشاء جدول نقاط البيع.
     */
    public function down(): void
    {
        Schema::dropIfExists('pos_terminals');
    }
};