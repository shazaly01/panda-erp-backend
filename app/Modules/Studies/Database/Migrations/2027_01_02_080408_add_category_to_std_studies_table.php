<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('std_studies', function (Blueprint $table): void {
            $table->string('category', 15)->nullable()->after('name')->comment('industry | agriculture | trade');
        });
    }

    public function down(): void
    {
        Schema::table('std_studies', function (Blueprint $table): void {
            $table->dropColumn('category');
        });
    }
};
