<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة عمود الرقم التسلسلي (number) لجدول مسيرات الرواتب المطابق لتسلسل hr_payroll_batch
     */
    public function up(): void
    {
        Schema::table('payroll_batches', function (Blueprint $table): void {
            if (!Schema::hasColumn('payroll_batches', 'number')) {
                $table->string('number', 50)
                    ->nullable()
                    ->unique()
                    ->after('id')
                    ->comment('الرقم التسلسلي الفريد لمسير الرواتب (مثل PB-2026-0001)');
            }
        });
    }

    /**
     * التراجع عن إضافة عمود الرقم التسلسلي
     */
    public function down(): void
    {
        Schema::table('payroll_batches', function (Blueprint $table): void {
            if (Schema::hasColumn('payroll_batches', 'number')) {
                $table->dropUnique(['number']);
                $table->dropColumn('number');
            }
        });
    }
};
