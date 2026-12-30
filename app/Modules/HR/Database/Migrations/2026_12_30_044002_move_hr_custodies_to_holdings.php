<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * نقل العهد المسجلة قبل نظام الكميات: كل عهدة قديمة قطعة واحدة في مكانها الحالي.
 * الأعمدة القديمة (status, employee_id, condition, received_date, return_date) تبقى كما هي ولا يقرأها النظام بعد الآن.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('hr_custodies')
            ->whereNotExists(fn ($query) => $query
                ->select(DB::raw(1))
                ->from('hr_custody_holdings')
                ->whereColumn('hr_custody_holdings.custody_id', 'hr_custodies.id'))
            ->orderBy('id')
            ->chunkById(500, function ($custodies): void {
                $now = now();

                DB::table('hr_custody_holdings')->insert($custodies->map(function ($custody) use ($now): array {
                    $isAssigned = $custody->status === 'assigned' && $custody->employee_id !== null;
                    $status = $custody->status === 'assigned' && ! $isAssigned ? 'available' : $custody->status;

                    return [
                        'custody_id' => $custody->id,
                        'status' => $status,
                        'employee_id' => $isAssigned ? $custody->employee_id : null,
                        'warehouse_id' => $status === 'returned_to_warehouse' ? $custody->warehouse_id : null,
                        'condition' => $custody->condition,
                        'quantity' => 1,
                        'received_date' => $isAssigned ? $custody->received_date : null,
                        'return_date' => $isAssigned ? null : $custody->return_date,
                        'created_at' => $custody->created_at ?? $now,
                        'updated_at' => $custody->updated_at ?? $now,
                    ];
                })->all());
            });
    }

    /**
     * لا يوجد ما يُعكس هنا: السطور تُحذف مع جدول hr_custody_holdings نفسه
     */
    public function down(): void {}
};
