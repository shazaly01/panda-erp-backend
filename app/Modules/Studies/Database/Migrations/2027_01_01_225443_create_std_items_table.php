<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_items', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('unit', 40)->comment('الوحدة التي يُسعَّر بها: جوال، كيلو، شهر');
            $table->boolean('follows_dollar')->default(false)->comment('يُقدَّر سعره بتغير الدولار بين تحديثين');
            $table->unsignedSmallInteger('valid_days')->default(30)->comment('بعدها يظهر السعر قديماً');
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_items');
    }
};
