<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة حقول التوزيع التراكمي ومصادر الصرف المباشر (بنك/خزينة) وفصل مرحلتي الصافي في جداول الرواتب
     */
    public function up(): void
    {
        Schema::table('payroll_batches', function (Blueprint $table): void {
            if (!Schema::hasColumn('payroll_batches', 'disbursement_mode')) {
                $table->string('disbursement_mode', 30)
                    ->default('current_first')
                    ->after('disbursement_percentage')
                    ->comment('سياسة التوزيع: current_first (الشهر الحالي أولاً ثم الفائض للتراكمي) أو cumulative_proportional (نسبي على إجمالي التراكمي)');
            }

            if (!Schema::hasColumn('payroll_batches', 'bank_account_id')) {
                $table->foreignId('bank_account_id')
                    ->nullable()
                    ->after('disbursement_mode')
                    ->constrained('bank_accounts')
                    ->nullOnDelete()
                    ->comment('الحساب البنكي المستخدم لصرف رواتب موظفي التحويل البنكي في هذا المسير');
            }

            if (!Schema::hasColumn('payroll_batches', 'box_id')) {
                $table->foreignId('box_id')
                    ->nullable()
                    ->after('bank_account_id')
                    ->constrained('boxes')
                    ->nullOnDelete()
                    ->comment('الخزينة المستخدمة لصرف رواتب موظفي الكاش في هذا المسير');
            }

            if (!Schema::hasColumn('payroll_batches', 'disbursement_journal_entry_id')) {
                $table->foreignId('disbursement_journal_entry_id')
                    ->nullable()
                    ->after('journal_entry_id')
                    ->constrained('journal_entries')
                    ->nullOnDelete()
                    ->comment('قيد الصرف المحاسبي المباشر من البنك/الخزينة لتخفيض ذمم الموظفين');
            }

            if (!Schema::hasColumn('payroll_batches', 'disbursed_at')) {
                $table->timestamp('disbursed_at')
                    ->nullable()
                    ->after('approved_by')
                    ->comment('تاريخ وتوقيت تنفيذ قيد الصرف الفعلي من البنك/الخزينة');
            }
        });

        Schema::table('payslips', function (Blueprint $table): void {
            if (!Schema::hasColumn('payslips', 'net_before_post_deductions')) {
                $table->decimal('net_before_post_deductions', 15, 2)
                    ->default(0)
                    ->after('total_deductions')
                    ->comment('صافي الراتب بعد الاستقطاعات القانونية (الضريبة والتأمين) وقبل خصومات ما بعد الصافي');
            }

            if (!Schema::hasColumn('payslips', 'post_net_deductions')) {
                $table->decimal('post_net_deductions', 15, 2)
                    ->default(0)
                    ->after('net_before_post_deductions')
                    ->comment('إجمالي الاستقطاعات المطبقة بعد الصافي (السلفية، الكشوفات، الجمعية، الصندوق)');
            }

            if (!Schema::hasColumn('payslips', 'previous_unpaid_balance')) {
                $table->decimal('previous_unpaid_balance', 15, 2)
                    ->default(0)
                    ->after('net_salary')
                    ->comment('الرصيد التراكمي غير المدفوع من أشهر سابقة وقت إعداد هذا المسير');
            }

            if (!Schema::hasColumn('payslips', 'paid_for_current')) {
                $table->decimal('paid_for_current', 15, 2)
                    ->default(0)
                    ->after('paid_amount')
                    ->comment('الجزء المصروف لتغطية صافي الشهر الحالي');
            }

            if (!Schema::hasColumn('payslips', 'paid_for_arrears')) {
                $table->decimal('paid_for_arrears', 15, 2)
                    ->default(0)
                    ->after('paid_for_current')
                    ->comment('الجزء المصروف لتسوية متأخرات وتراكمي الأشهر السابقة');
            }

            if (!Schema::hasColumn('payslips', 'closing_unpaid_balance')) {
                $table->decimal('closing_unpaid_balance', 15, 2)
                    ->default(0)
                    ->after('remaining_amount')
                    ->comment('إجمالي الرصيد التراكمي المتبقي للموظف بعد صرف هذا المسير');
            }

            if (!Schema::hasColumn('payslips', 'payment_method')) {
                $table->string('payment_method', 20)
                    ->default('bank')
                    ->after('closing_unpaid_balance')
                    ->comment('طريقة صرف هذه القسيمة: bank (بنك) أو cash (نقدي)');
            }
        });

        // تهيئة القيم التاريخية للقسائم السابقة لضمان اتساق البيانات
        DB::table('payslips')->update([
            'net_before_post_deductions' => DB::raw('net_salary'),
            'post_net_deductions'        => 0,
            'paid_for_current'           => DB::raw('paid_amount'),
            'paid_for_arrears'           => 0,
            'closing_unpaid_balance'     => DB::raw('remaining_amount'),
        ]);
    }

    /**
     * التراجع عن التعديلات
     */
    public function down(): void
    {
        Schema::table('payslips', function (Blueprint $table): void {
            $columns = [
                'net_before_post_deductions',
                'post_net_deductions',
                'previous_unpaid_balance',
                'paid_for_current',
                'paid_for_arrears',
                'closing_unpaid_balance',
                'payment_method',
            ];

            foreach ($columns as $column) {
                if (Schema::hasColumn('payslips', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('payroll_batches', function (Blueprint $table): void {
            if (Schema::hasColumn('payroll_batches', 'disbursement_journal_entry_id')) {
                $table->dropConstrainedForeignId('disbursement_journal_entry_id');
            }
            if (Schema::hasColumn('payroll_batches', 'box_id')) {
                $table->dropConstrainedForeignId('box_id');
            }
            if (Schema::hasColumn('payroll_batches', 'bank_account_id')) {
                $table->dropConstrainedForeignId('bank_account_id');
            }
            if (Schema::hasColumn('payroll_batches', 'disbursement_mode')) {
                $table->dropColumn('disbursement_mode');
            }
            if (Schema::hasColumn('payroll_batches', 'disbursed_at')) {
                $table->dropColumn('disbursed_at');
            }
        });
    }
};
