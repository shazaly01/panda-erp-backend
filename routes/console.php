<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes & Task Scheduling
|--------------------------------------------------------------------------
|
| هذا الملف مسؤول عن تسجيل أوامر Artisan التفاعلية وجدولة كافة المهام
| التلقائية التي تعمل في خلفية النظام عبر Cron.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// جدولة أمر تسجيل الحضور التلقائي الخاص بمديول الموارد البشرية
// يعمل يومياً الساعة 11:30 مساءً بتوقيت السيرفر
Schedule::command('hr:record-auto-attendance')->dailyAt('23:30');

// تنفيذ القرارات الوظيفية التي حان موعدها. المتعثر (كعهدة لم تُستلم) يُعاد حتى يزول المانع
Schedule::command('hr:execute-employee-actions')->everyThirtyMinutes()->withoutOverlapping(10);

// جدولة أمر النسخ الاحتياطي التلقائي مع توزيع حتمي للدقيقة حسب اسم قاعدة البيانات لمنع تصادم موارد السيرفر
if (config('erp_backup.schedule.enabled', true)) {
    $dbConnection = (string) config('database.default', 'mysql');
    $dbName       = (string) config("database.connections.{$dbConnection}.database", config('app.name', 'erp'));
    $backupMinute = abs(crc32($dbName)) % 60;
    $everyHours   = max(1, min(23, (int) config('erp_backup.schedule.every_hours', 5)));
    $timezone     = (string) config('erp_backup.timezone', config('app.timezone', 'UTC'));

    Schedule::command('panda:auto-backup')
        ->cron("{$backupMinute} */{$everyHours} * * *")
        ->timezone($timezone)
        ->withoutOverlapping(60)
        ->runInBackground()
        ->onOneServer();
}

// ولاء العملاء: إنهاء النقاط المنتهية ومراجعة المستويات وقيد التزام أمس
if (config('loyalty.enabled')) {
    Schedule::command('loyalty:daily')
        ->dailyAt('02:30')
        ->withoutOverlapping(60)
        ->runInBackground();
}

// إشعارات تطبيق الدراسات التي كتبها صاحب النظام
if (config('studies.enabled')) {
    Schedule::command('studies:send-notifications')
        ->everyMinute()
        ->withoutOverlapping(5)
        ->runInBackground();
}

// إشعارات تطبيق مرضى العيادات: لا تُجدول إلا عند تفعيل التطبيق، وتعمل في الخلفية حتى لا تؤخر بقية المهام
if (config('clinic.patient_app.enabled')) {
    Schedule::command('clinic:send-patient-notifications')
        ->everyMinute()
        ->withoutOverlapping(5)
        ->runInBackground();
}
