<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * محرك الحضور يكتب حالات يوم الراحة (off_day) والاستثناء (exception_day) والإيقاف (suspended)،
 * والعمود كان يقبل أربع حالات فقط فيرفضها.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_attendance_logs', function (Blueprint $table) {
            $table->string('status', 20)->default('present')->change();
        });
    }

    public function down(): void
    {
        // تبقى الحالات الجديدة مقبولة حتى لا تضيع سجلات حُفظت بها
        Schema::table('hr_attendance_logs', function (Blueprint $table) {
            $table->enum('status', ['present', 'absent', 'late', 'on_leave', 'off_day', 'exception_day', 'suspended'])
                ->default('present')
                ->change();
        });
    }
};
