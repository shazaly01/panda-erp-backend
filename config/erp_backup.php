<?php

return [

    /*
    |--------------------------------------------------------------------------
    | قرص ومسارات التخزين المحلية
    |--------------------------------------------------------------------------
    */
    'disk' => env('BACKUP_DISK', 'backups'),

    // المجلد الفرعي للنسخ السليمة داخل قرص backups (storage/app/backups/online)
    'online_dir' => 'online',

    // المجلد الفرعي المعزول لنسخ الطوارئ قبل الاستعادة (storage/app/backups/emergency)
    'emergency_dir' => 'emergency',

    // المسار المؤقت لعمليات البث وفك الضغط (storage/app/backup-temp)
    'temp_path' => storage_path('app' . DIRECTORY_SEPARATOR . 'backup-temp'),

    /*
    |--------------------------------------------------------------------------
    | مسار أدوات MySQL والمنطقة الزمنية
    |--------------------------------------------------------------------------
    */
    // يُترك فارغاً في Linux أو WAMP ليتم الكشف التلقائي، ويُخصص فقط عند الحاجة
    'mysql_binary_path' => env('MYSQL_BINARY_PATH'),

    'timezone' => env('BACKUP_TIMEZONE', env('APP_TIMEZONE', 'UTC')),

    /*
    |--------------------------------------------------------------------------
    | سياسة الاحتفاظ والأداء والمهل الزمنية
    |--------------------------------------------------------------------------
    */
    // أقصى عدد للنسخ المحتفظ بها محلياً لكل قاعدة بيانات قبل التدوير التلقائي
    'retention_count' => (int) env('BACKUP_RETENTION_COUNT', 50),

    // مستوى ضغط Gzip (من 1 إلى 9)؛ المستوى 6 يعطي أفضل توازن بين السرعة والحجم
    'compression_level' => (int) env('BACKUP_COMPRESSION_LEVEL', 6),

    // المهلة القصوى لعمليات التفريغ أو الاستيراد بالثواني (10 دقائق)
    'process_timeout' => (int) env('BACKUP_PROCESS_TIMEOUT', 600),

    // مدة القفل الذري بالثواني لمنع تداخل النسخ اليدوي والتلقائي والاستعادة
    'lock_seconds' => (int) env('BACKUP_LOCK_SECONDS', 3600),

    // صلاحية رابط التحميل الموقّع المؤقت بالدقائق
    'download_url_ttl_minutes' => (int) env('BACKUP_DOWNLOAD_URL_TTL', 2),

    // الحد الأقصى لحجم ملف النسخة المرفوعة للاستعادة بالكيلوبايت (500 ميجابايت)
    'max_upload_size_kb' => (int) env('BACKUP_MAX_UPLOAD_SIZE_KB', 512000),

    /*
    |--------------------------------------------------------------------------
    | إعدادات الجدولة التلقائية
    |--------------------------------------------------------------------------
    */
    'schedule' => [
        'enabled' => (bool) env('BACKUP_SCHEDULE_ENABLED', true),
        'every_hours' => (int) env('BACKUP_SCHEDULE_HOURS', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | النسخ السحابي الخارجي الصامت (Off-site Sync)
    |--------------------------------------------------------------------------
    | معطّل افتراضياً؛ عند تفعيله من .env يتم دفع نسخة إضافية للقرص السحابي (مثل S3 أو R2)
    */
    'cloud' => [
        'enabled' => (bool) env('BACKUP_CLOUD_ENABLED', false),
        'disk' => env('BACKUP_CLOUD_DISK', 's3'),
        'path_prefix' => env('BACKUP_CLOUD_PREFIX', 'backups'),
        'retention_count' => (int) env('BACKUP_CLOUD_RETENTION_COUNT', 30),
    ],

];