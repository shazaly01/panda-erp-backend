<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * ما تحتاجه الإجراءات الوظيفية لتعمل في المنشآت القائمة دون Seeder. لا يُعدّل أي سجل موجود:
     * 1. تسلسل ترقيم القرارات.
     * 2. بند راتب مكافأة نهاية الخدمة، حتى تُقيد على حسابها لا على حساب الحوافز.
     */
    public function up(): void
    {
        $now = now();

        if (! DB::table('sequences')->where('model', 'hr_employee_action')->whereNull('branch_id')->exists()) {
            DB::table('sequences')->insert([
                'model'           => 'hr_employee_action',
                'branch_id'       => null,
                'format'          => 'HR-{Y}-{00000}',
                'reset_frequency' => 'yearly',
                'next_value'      => 1,
                'current_year'    => $now->year,
                'current_month'   => $now->month,
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);
        }

        if (! DB::table('salary_rules')->where('code', 'END_OF_SERVICE')->exists()) {
            DB::table('salary_rules')->insert([
                'name'                => 'مكافأة نهاية الخدمة',
                'code'                => 'END_OF_SERVICE',
                'category'            => 'allowance',
                'deduction_stage'     => 'pre_net',
                'type'                => 'input',
                'value'               => 0,
                'account_mapping_key' => 'hr_eosb_expense',
                'description'         => 'تستقبل المكافأة المكتوبة في قرار إنهاء الخدمة',
                'is_active'           => true,
                'created_at'          => $now,
                'updated_at'          => $now,
            ]);
        }
    }

    /**
     * بيانات قد تُبنى عليها قرارات ومسيرات بعد التشغيل، فلا تُحذف عند التراجع
     */
    public function down(): void
    {
        //
    }
};
