<?php

declare(strict_types=1);

return [

    // أبعد يوم يحجز له الاستقبال، ويكفي لمراجعات الحمل الشهرية
    'staff_booking_days_ahead' => 90,

    /*
    |--------------------------------------------------------------------------
    | تطبيق المرضى (الهاتف)
    |--------------------------------------------------------------------------
    |
    | مغلق افتراضياً: لا يعمل أي مسار تحت api/clinic/patient ولا تُجدول إشعاراته
    | إلا عند تفعيله صراحةً في ملف البيئة الخاص بالعميل.
    |
    */

    'patient_app' => [

        'enabled' => (bool) env('CLINIC_PATIENT_APP_ENABLED', false),

        // مفتاح الدولة لتوحيد صيغة أرقام الحسابات (تُحفظ دائماً دولياً بدون + أو 00)
        'country_code' => (string) env('CLINIC_PHONE_COUNTRY_CODE', '249'),

        'otp' => [
            'ttl_minutes'       => 5,
            'max_attempts'      => 5,
            'resend_seconds'    => 60,
            'max_per_phone'     => 3,   // خلال per_phone_minutes
            'per_phone_minutes' => 15,

            // سقف يومي يحمي رصيد الرسائل المشترك مع بقية النظام
            'daily_cap' => (int) env('CLINIC_OTP_DAILY_CAP', 300),

            // صيغة الرقم المرسل لمزود الرسائل: international (2499...) أو local (09...)
            'sms_phone_format' => (string) env('CLINIC_SMS_PHONE_FORMAT', 'international'),

            // للتطوير المحلي فقط: يعيد الرمز في الاستجابة بدل إرساله (يُتجاهل خارج بيئة local)
            'expose_code' => (bool) env('CLINIC_OTP_EXPOSE_CODE', false),

            // حساب ثابت لمراجعي متجر التطبيقات (يُترك فارغاً عند عدم الحاجة)
            'review_phone' => env('CLINIC_REVIEW_PHONE'),
            'review_code'  => env('CLINIC_REVIEW_CODE'),
        ],

        // مهلة إكمال بيانات الحساب الجديد بعد التحقق من الرقم
        'registration_ttl_minutes' => 15,

        // يغطي المراجعة الشهرية (4 أسابيع) مع أسبوع قبلها
        'booking_days_ahead' => 35,

        'notifications' => [
            // المسار الكامل لملف حساب خدمة Firebase (خارج المستودع). بدونه لا يُرسل أي إشعار
            'firebase_credentials' => env('CLINIC_FIREBASE_CREDENTIALS'),
            // رمز هذه العيادة كما هو في قائمة عيادات التطبيق، ليفتح الإشعار العيادة التي أرسلته
            'clinic_code'          => env('CLINIC_APP_CODE'),
            'near_turn_threshold'  => 2,
            'reminder_hour'        => 18,
        ],
    ],

];
