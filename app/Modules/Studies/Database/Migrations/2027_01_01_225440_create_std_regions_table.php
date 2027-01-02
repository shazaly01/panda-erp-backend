<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('std_regions', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            $table->boolean('is_active')->default(false)->index()->comment('المفتوحة وحدها تظهر في التطبيق');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('std_regions');
    }
};
