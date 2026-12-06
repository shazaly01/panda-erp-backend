<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('inventory_units', function (Blueprint $table) {
            $table->string('symbol', 20)
                ->nullable()
                ->comment('رمز الوحدة مثل: كجم، قطعة، لتر')
                ->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inventory_units', function (Blueprint $table) {
            $table->string('symbol', 20)
                ->nullable(false)
                ->comment('رمز الوحدة مثل: كجم، قطعة، لتر')
                ->change();
        });
    }
};