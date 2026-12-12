<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * دعم تسجيل تسويات قسائم الرواتب المفتوحة الناتجة عن سندات الصرف المحاسبية (Voucher)
     * مع السماح بأن يكون مصدر التسوية إما مسير رواتب لاحق (source_batch_id) أو سند صرف (voucher_id)
     */
    public function up(): void
    {
        Schema::table('hr_payslip_settlements', function (Blueprint $table): void {
            $table->dropForeign(['source_batch_id']);
        });

        Schema::table('hr_payslip_settlements', function (Blueprint $table): void {
            $table->unsignedBigInteger('source_batch_id')
                ->nullable()
                ->comment('المسير اللاحق الذي قام بصرف الفائض لتسوية المتأخرات (اختياري عند التسوية عبر سند صرف)')
                ->change();

            $table->foreign('source_batch_id')
                ->references('id')
                ->on('payroll_batches')
                ->cascadeOnDelete();

            if (!Schema::hasColumn('hr_payslip_settlements', 'voucher_id')) {
                $table->foreignId('voucher_id')
                    ->nullable()
                    ->after('source_batch_id')
                    ->constrained('vouchers')
                    ->cascadeOnDelete()
                    ->comment('سند الصرف المحاسبي الذي قام بتسوية جزء أو كل رصيد القسيمة المفتوحة');

                $table->index('voucher_id', 'hr_payslip_settlements_voucher_idx');
            }
        });
    }

    /**
     * التراجع عن دعم voucher_id في جدول تسويات القسائم
     */
    public function down(): void
    {
        Schema::table('hr_payslip_settlements', function (Blueprint $table): void {
            if (Schema::hasColumn('hr_payslip_settlements', 'voucher_id')) {
                $table->dropForeign(['voucher_id']);
                $table->dropIndex('hr_payslip_settlements_voucher_idx');
                $table->dropColumn('voucher_id');
            }

            $table->dropForeign(['source_batch_id']);
        });

        Schema::table('hr_payslip_settlements', function (Blueprint $table): void {
            $table->unsignedBigInteger('source_batch_id')->nullable(false)->change();

            $table->foreign('source_batch_id')
                ->references('id')
                ->on('payroll_batches')
                ->cascadeOnDelete();
        });
    }
};
