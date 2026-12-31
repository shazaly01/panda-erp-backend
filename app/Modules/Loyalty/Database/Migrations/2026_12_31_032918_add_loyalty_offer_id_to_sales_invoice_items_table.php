<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_invoice_items', function (Blueprint $table): void {
            $table->foreignId('loyalty_offer_id')->nullable()
                ->comment('العرض الذي أعطى خصم السطر، وفارغ: خصم يدوي أو بلا خصم')
                ->constrained('loy_offers')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sales_invoice_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('loyalty_offer_id');
        });
    }
};
