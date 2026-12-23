<?php

namespace App\Modules\HR\Database\Seeders;

use Illuminate\Database\Seeder;
use App\Modules\HR\Models\SalaryStructure;
use App\Modules\HR\Models\SalaryRule;

class SalaryStructureSeeder extends Seeder
{
    public function run(): void
    {
        // 1. إنشاء الهيكل
        $structure = SalaryStructure::updateOrCreate(
            ['name' => 'هيكل الراتب القياسي'],
            ['description' => 'يشمل الأساسي، السكن، النقل، التأمينات، خصم الإجازات غير المدفوعة، السلف والجمعية']
        );

        // 2. الترتيب مهم: الأساسي -> البدلات -> الاستقطاعات
        // ملاحظة: قواعد مصادر النظام (المكافآت، البدلات والاستقطاعات المتغيرة، الجزاءات) تُضاف تلقائياً للقسيمة عند وجود مبالغ لها
        // ولا يوجد خصم آلي للغياب: يصدر بقرار تأديبي معتمد يصل للمسير عبر مصدر الجزاءات
        $sequences = [
            'BASIC'        => 1,
            'HOUSING'      => 2,
            'TRANS'        => 3,
            'GOSI'         => 10,
            'UNPAID_LEAVE' => 11,
            'LOAN'         => 12,
            'SOCIETY'      => 13,
        ];

        $rules = SalaryRule::whereIn('code', array_keys($sequences))->get();

        $syncData = [];
        foreach ($rules as $rule) {
            $syncData[$rule->id] = ['sequence' => $sequences[$rule->code]];
        }

        // 3. الإضافة دون فصل أي قواعد أضافتها المنشأة للهيكل مسبقاً
        $structure->rules()->syncWithoutDetaching($syncData);
    }
}
