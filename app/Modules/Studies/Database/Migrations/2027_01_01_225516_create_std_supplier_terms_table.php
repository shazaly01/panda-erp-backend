<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_supplier_terms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('supplier_id')->unique()->constrained('partners')->cascadeOnDelete();
            $table->string('commission_type', 10)->comment('percent | fixed');
            $table->decimal('commission_value', 18, 2);
            $table->boolean('covers_repeat_orders')->default(false)->comment('هل تشمل طلبات العميل التالية');
            $table->string('notes', 500)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_supplier_terms');
    }
};
