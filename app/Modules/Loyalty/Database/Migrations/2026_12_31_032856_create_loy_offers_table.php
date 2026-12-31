<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loy_offers', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 150);
            $table->string('type', 10)->comment('price: تخفيض سعر | gift: هدية منتج');
            $table->string('discount_type', 15)->nullable()->comment('percentage | amount | fixed_price (لعرض السعر)');
            $table->decimal('discount_value', 15, 4)->nullable();
            $table->string('audience', 10)->default('segments')->comment('everyone | members | segments');
            $table->string('code', 50)->nullable()->index()->comment('إن وُجد فلا يعمل العرض إلا بكتابته');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('stopped_at')->nullable()->comment('إيقاف مبكر، ويبقى العرض سارياً على ما بيع قبله');
            $table->unsignedInteger('max_per_invoice')->nullable()->comment('أقصى تكرار للهدية في الفاتورة');
            $table->unsignedInteger('max_per_member')->nullable()->comment('أقصى فواتير يستفيد بها العضو');
            $table->unsignedInteger('max_uses')->nullable()->comment('أقصى فواتير للعرض كله');
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();
            $table->index(['starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loy_offers');
    }
};
