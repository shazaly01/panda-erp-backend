<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class AutoBackupCommand extends Command
{
    /**
     * الاسم البرمجي للأمر والمعاملات المتاحة
     *
     * @var string
     */
    protected $signature = 'panda:auto-backup {--force : تجاوز قفل منع تداخل وتكرار المهام في حال تعليقه}';

    /**
     * وصف الأمر البرمجي الذي يظهر في قائمة Artisan
     *
     * @var string
     */
    protected $description = 'إنشاء نسخة احتياطية تلقائية مضغوطة لقاعدة بيانات MySQL مع التدوير التلقائي والمزامنة السحابية الاختيارية';

    /**
     * تنفيذ الأمر البرمجي
     */
    public function handle(BackupService $backupService): int
    {
        $this->info('=== بدء عملية النسخ الاحتياطي التلقائي لمنظومة ERP ===');

        $isForce = (bool) $this->option('force');

        try {
            $result = $backupService->generateBackup($isForce);

            $cloudStatus    = !empty($result['cloud_synced']) ? ' | السحابة: تمت المزامنة' : '';
            $successMessage = "تمت عملية النسخ الاحتياطي التلقائي بنجاح. الملف: {$result['filename']} | الحجم: {$result['size']}{$cloudStatus}";

            $this->info($successMessage);
            Log::info($successMessage);

            return Command::SUCCESS;
        } catch (Throwable $e) {
            $message = $e->getMessage();

            if (str_contains($message, 'قيد التنفيذ حالياً')) {
                $this->warn($message);
                Log::warning('تخطي النسخ الاحتياطي التلقائي بسبب وجود عملية نشطة: ' . $message);

                return Command::SUCCESS;
            }

            $errorMessage = 'حدث خطأ حرج أثناء عملية النسخ الاحتياطي التلقائي: ' . $message;
            $this->error($errorMessage);
            Log::error($errorMessage);

            return Command::FAILURE;
        }
    }
}