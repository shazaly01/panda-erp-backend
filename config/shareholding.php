<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | موديول المساهمين وتوزيع الأرباح
    |--------------------------------------------------------------------------
    |
    | مغلق افتراضياً: لا تعمل مساراته ولا يظهر في الواجهة إلا بعد تفعيله في ملف
    | البيئة الخاص بالعميل، ثم تشغيل: php artisan shareholding:install
    |
    */

    'enabled' => (bool) env('SHAREHOLDING_ENABLED', false),

    // مهلة بت مجلس الإدارة في طلب الاستقالة
    'resignation_decision_months' => 6,

    // مهلة رد قيمة الأسهم لمن فقد عضويته
    'redemption_months' => 12,

    /*
    | قوالب جاهزة لسياسة توزيع الفائض. النسب من صافي الفائض، والباقي للأعضاء.
    | account_key: مفتاح التوجيه المحاسبي للبند.
    */
    'policy_templates' => [
        'cooperative' => [
            'name'            => 'جمعية تعاونية',
            'members_percent' => 100,
            'lines'           => [
                ['name' => 'الاحتياطي القانوني', 'type' => 'legal_reserve', 'percent' => 15, 'account_key' => 'shareholding_legal_reserve'],
                ['name' => 'مكافأة مجلس الإدارة', 'type' => 'fund', 'percent' => 10, 'account_key' => 'shareholding_board_payable'],
                ['name' => 'دعم الحركة التعاونية', 'type' => 'fund', 'percent' => 4, 'account_key' => 'shareholding_fund_cooperative'],
                ['name' => 'مال التدريب', 'type' => 'fund', 'percent' => 3, 'account_key' => 'shareholding_fund_training'],
                ['name' => 'مال التنمية', 'type' => 'fund', 'percent' => 2, 'account_key' => 'shareholding_fund_development'],
                ['name' => 'مال الإعلام', 'type' => 'fund', 'percent' => 1, 'account_key' => 'shareholding_fund_media'],
            ],
        ],
        'company' => [
            'name'            => 'شركة',
            'members_percent' => 100,
            'lines'           => [
                ['name' => 'الاحتياطي القانوني', 'type' => 'legal_reserve', 'percent' => 10, 'account_key' => 'shareholding_legal_reserve'],
            ],
        ],
    ],

];
