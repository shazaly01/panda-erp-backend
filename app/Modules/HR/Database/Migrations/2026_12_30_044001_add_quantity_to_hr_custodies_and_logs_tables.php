<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_custodies', function (Blueprint $table) {
            $table->unsignedInteger('quantity')->default(1)->after('reference_number');
        });

        Schema::table('hr_custody_logs', function (Blueprint $table) {
            $table->unsignedInteger('quantity')->default(1)->after('action');
        });
    }

    public function down(): void
    {
        Schema::table('hr_custody_logs', function (Blueprint $table) {
            $table->dropColumn('quantity');
        });

        Schema::table('hr_custodies', function (Blueprint $table) {
            $table->dropColumn('quantity');
        });
    }
};
