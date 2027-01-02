<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('whatsapp_phone', 20)->nullable()->comment('الرقم الذي يراسله صاحب الطلب');
            $table->string('app_url', 255)->nullable()->comment('رابط التطبيق في المتجر، يُكتب أسفل الدراسة المنشورة');
            $table->decimal('estimate_threshold_percent', 5, 2)->default(1)->comment('أقل تغير في الدولار يجعل السعر المؤكد تقديرياً');
            $table->text('disclaimer')->nullable();
            $table->text('commission_notice')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_settings');
    }
};
