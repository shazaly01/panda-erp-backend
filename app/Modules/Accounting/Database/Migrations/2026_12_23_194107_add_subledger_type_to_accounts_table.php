<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * تفعيل الدفتر المساعد (Sub-Ledger):
     * 1. عمود subledger_type يحدد دور الحساب الرئيسي (ذمم عملاء / ذمم موردين / سلف موظفين).
     * 2. فهرس مركّب (الحساب + الطرف) لتسريع أرصدة وكشوف الأطراف.
     * 3. تعليم الحسابات الرئيسية القائمة من جدول الربط المحاسبي وحسابات الشركاء الخاصة.
     *    العملية إضافية: لا تغيّر أي حساب يحمل دوراً مسبقاً ولا تمس أي مبلغ.
     */
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            if (!Schema::hasColumn('accounts', 'subledger_type')) {
                $table->string('subledger_type', 30)
                    ->nullable()
                    ->after('requires_cost_center')
                    ->index()
                    ->comment('receivable | payable | employee_advance = حساب رئيسي يُلزم كل سطر بطرف مساعد');
            }
        });

        Schema::table('journal_entry_details', function (Blueprint $table): void {
            $table->index(['account_id', 'party_type', 'party_id'], 'jed_account_party_index');
        });

        $this->markControlAccounts();
    }

    public function down(): void
    {
        Schema::table('journal_entry_details', function (Blueprint $table): void {
            $table->dropIndex('jed_account_party_index');
        });

        Schema::table('accounts', function (Blueprint $table): void {
            if (Schema::hasColumn('accounts', 'subledger_type')) {
                $table->dropIndex(['subledger_type']);
                $table->dropColumn('subledger_type');
            }
        });
    }

    /**
     * تعليم الحسابات الرئيسية: الحسابات العامة من الربط المحاسبي أولاً، ثم الحسابات الخاصة بالشركاء
     */
    protected function markControlAccounts(): void
    {
        $mappingRoles = [
            'sales_receivables' => 'receivable',
            'sales_receivable'  => 'receivable',
            'purchases_payable' => 'payable',
            'hr_employee_loans' => 'employee_advance',
        ];

        foreach ($mappingRoles as $key => $role) {
            $accountIds = DB::table('account_mappings')
                ->where('key', $key)
                ->whereNull('deleted_at')
                ->whereNotNull('account_id')
                ->pluck('account_id')
                ->all();

            $this->assignRole($accountIds, $role);
        }

        $this->assignRole(
            DB::table('partners')->whereNotNull('receivable_account_id')->distinct()->pluck('receivable_account_id')->all(),
            'receivable'
        );

        $this->assignRole(
            DB::table('partners')->whereNotNull('payable_account_id')->distinct()->pluck('payable_account_id')->all(),
            'payable'
        );
    }

    /**
     * إسناد الدور للحسابات التي لا تحمل دوراً بعد فقط (أول دور يُسند هو المعتمد)
     */
    protected function assignRole(array $accountIds, string $role): void
    {
        if (empty($accountIds)) {
            return;
        }

        DB::table('accounts')
            ->whereIn('id', $accountIds)
            ->whereNull('subledger_type')
            ->update(['subledger_type' => $role]);
    }
};
