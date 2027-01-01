<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** المريض يعرف عمره لا تاريخ ميلاده: يُحفظ التاريخ محسوباً من العمر مع هذه العلامة. */
    public function up(): void
    {
        Schema::table('clinic_patients', function (Blueprint $table): void {
            $table->boolean('birth_date_is_approximate')->default(false)->after('birth_date');
        });
    }

    public function down(): void
    {
        Schema::table('clinic_patients', function (Blueprint $table): void {
            $table->dropColumn('birth_date_is_approximate');
        });
    }
};
