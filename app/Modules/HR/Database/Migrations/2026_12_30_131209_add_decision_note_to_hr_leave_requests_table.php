<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_leave_requests', function (Blueprint $table) {
            $table->string('decision_note', 500)
                ->nullable()
                ->after('approved_by')
                ->comment('سبب الرفض أو الإلغاء، أو أثر العودة المبكرة. يراه صاحب الطلب');
        });
    }

    public function down(): void
    {
        Schema::table('hr_leave_requests', function (Blueprint $table) {
            $table->dropColumn('decision_note');
        });
    }
};
