<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * قسم قائمة الدخل (Multi-Step Income Statement):
     * 1. عمود income_statement_section يحدد قسم الحساب في قائمة الدخل (إيراد تشغيلي، تكلفة مبيعات، ...).
     *    القسم يُورث للأبناء من أقرب جد يحمله، والحساب بلا قسم يُصنَّف حسب نوعه (إيراد/مصروف تشغيلي).
     * 2. تعليم الحسابات الجذرية لدليل الحسابات القياسي فقط عند تطابق الكود والنوع معاً.
     *    العملية إضافية: لا تغيّر أي حساب يحمل قسماً مسبقاً ولا تمس أي مبلغ.
     */
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            if (!Schema::hasColumn('accounts', 'income_statement_section')) {
                $table->string('income_statement_section', 30)
                    ->nullable()
                    ->after('subledger_type')
                    ->comment('operating_revenue | cost_of_sales | operating_expense | other_revenue | other_expense');
            }
        });

        $this->markStandardRootAccounts();
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            if (Schema::hasColumn('accounts', 'income_statement_section')) {
                $table->dropColumn('income_statement_section');
            }
        });
    }

    /**
     * الحسابات الجذرية في الدليل القياسي (ChartOfAccountsSeeder): الكود => [النوع، القسم]
     */
    protected function markStandardRootAccounts(): void
    {
        $standardRoots = [
            '4' => ['revenue', 'operating_revenue'],
            '5' => ['expense', 'cost_of_sales'],
            '6' => ['expense', 'operating_expense'],
            '7' => ['revenue', 'other_revenue'],
            '8' => ['expense', 'other_expense'],
        ];

        foreach ($standardRoots as $code => [$type, $section]) {
            DB::table('accounts')
                ->whereNull('parent_id')
                ->where('code', $code)
                ->where('type', $type)
                ->whereNull('income_statement_section')
                ->update(['income_statement_section' => $section]);
        }
    }
};
