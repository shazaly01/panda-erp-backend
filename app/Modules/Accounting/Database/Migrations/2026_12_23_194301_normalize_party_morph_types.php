<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * توحيد صيغة تخزين أنواع الأطراف والمراجع على الاسم الكامل للفئة (FQCN) وهو الصيغة المعتمدة في كل الكود،
     * وإزالة الأسماء المختصرة القديمة ('partner' / 'employee') التي كانت تُنتجها خريطة الـ morphMap.
     * بعد هذه الهجرة لا توجد إلا صيغة واحدة، فلا يفوّت أي استعلام رصيد أو كشف حساب سطراً.
     */
    public function up(): void
    {
        $aliases = [
            'partner'  => 'App\\Modules\\Core\\Models\\Partner',
            'employee' => 'App\\Modules\\HR\\Models\\Employee',
        ];

        $columns = [
            ['journal_entry_details', 'party_type'],
            ['voucher_details', 'party_type'],
            ['voucher_details', 'reference_type'],
            ['journal_entries', 'reference_type'],
            ['inventory_stock_movements', 'reference_type'],
            ['documents', 'documentable_type'],
        ];

        foreach ($columns as [$table, $column]) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
                continue;
            }

            foreach ($aliases as $alias => $class) {
                DB::table($table)->where($column, $alias)->update([$column => $class]);
            }
        }
    }

    /**
     * لا تراجع: الصيغة الكاملة مقروءة دائماً، وإرجاع الاختصار سيعيد ازدواجية البيانات
     */
    public function down(): void
    {
        //
    }
};
