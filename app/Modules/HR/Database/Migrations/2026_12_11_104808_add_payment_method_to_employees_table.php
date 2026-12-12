<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة طريقة صرف الراتب الافتراضية للموظف (تحويل بنكي أو نقدي/كاش)
     */
    public function up(): void
    {
        if (!Schema::hasColumn('employees', 'payment_method')) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->string('payment_method', 20)
                    ->default('bank')
                    ->after('employment_type')
                    ->index()
                    ->comment('طريقة صرف الراتب: bank (تحويل بنكي) أو cash (نقدي/كاش)');
            });
        }
    }

    /**
     * التراجع عن التعديل
     */
    public function down(): void
    {
        if (Schema::hasColumn('employees', 'payment_method')) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->dropIndex(['payment_method']);
                $table->dropColumn('payment_method');
            });
        }
    }
};
