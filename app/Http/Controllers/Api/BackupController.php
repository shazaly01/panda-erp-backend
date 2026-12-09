<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Backup\BackupFileRequest;
use App\Http\Requests\Backup\UploadRestoreBackupRequest;
use App\Services\BackupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class BackupController extends Controller
{
    public function __construct(
        protected BackupService $backupService
    ) {
    }

    /**
     * جلب قائمة كافة ملفات النسخ الاحتياطي الخاصة بقاعدة البيانات الحالية
     * GET /api/backups
     * الصلاحية: backup.view
     */
    public function index(): JsonResponse
    {
        try {
            $backups = $this->backupService->getBackupsList();

            return response()->json([
                'success' => true,
                'data'    => $backups,
            ]);
        } catch (Throwable $e) {
            Log::error('فشل جلب قائمة النسخ الاحتياطية: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ فني أثناء جلب قائمة النسخ الاحتياطية من السيرفر.',
            ], 500);
        }
    }

    /**
     * إنشاء نسخة احتياطية جديدة يدوياً مع التدوير التلقائي
     * POST /api/backups
     * الصلاحية: backup.create
     */
    public function store(): JsonResponse
    {
        try {
            $backup = $this->backupService->generateBackup();

            return response()->json([
                'success' => true,
                'message' => 'تم إنشاء النسخة الاحتياطية بنجاح وتدوير الملفات القديمة تلقائياً.',
                'data'    => $backup,
            ], 201);
        } catch (Throwable $e) {
            Log::error('فشل إنشاء نسخة احتياطية يدوية: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $this->resolveErrorStatusCode($e));
        }
    }

    /**
     * توليد رابط تحميل موقّع مؤقت وآمن (لا يتطلب تمرير التوكن في المتصفح)
     * GET /api/backups/download-url?file_name=...
     * الصلاحية: backup.download
     */
    public function getDownloadUrl(BackupFileRequest $request): JsonResponse
    {
        try {
            $fileName    = $request->safeFileName();
            $downloadUrl = $this->backupService->generateDownloadUrl($fileName);

            return response()->json([
                'success' => true,
                'data'    => [
                    'file_name' => $fileName,
                    'url'       => $downloadUrl,
                ],
            ]);
        } catch (Throwable $e) {
            Log::error('فشل توليد رابط تحميل النسخة الاحتياطية: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $this->resolveErrorStatusCode($e));
        }
    }

    /**
     * تحميل ملف النسخة الاحتياطية عبر الرابط الموقّع المؤقت
     * GET /api/backups/download?file_name=...&expires=...&signature=...
     * الحماية: signed:relative
     */
    public function download(BackupFileRequest $request): BinaryFileResponse|JsonResponse
    {
        try {
            $fileName = $request->safeFileName();
            $filePath = $this->backupService->getDownloadFilePath($fileName);

            return response()->download($filePath, $fileName, [
                'Content-Type' => 'application/gzip',
            ]);
        } catch (Throwable $e) {
            Log::error('فشل تحميل ملف النسخة الاحتياطية: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $this->resolveErrorStatusCode($e));
        }
    }

    /**
     * استعادة قاعدة البيانات من ملف نسخة محفوظ على السيرفر مع حماية الطوارئ والتراجع التلقائي
     * POST /api/backups/restore
     * الصلاحية: backup.restore
     */
    public function restore(BackupFileRequest $request): JsonResponse
    {
        try {
            $fileName = $request->safeFileName();
            $result   = $this->backupService->restoreBackup($fileName);

            return response()->json([
                'success' => true,
                'message' => $result['message'] ?? 'تمت استعادة قاعدة البيانات بنجاح تام.',
                'data'    => $result,
            ]);
        } catch (Throwable $e) {
            Log::error('فشلت عملية استعادة قاعدة البيانات: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $this->resolveErrorStatusCode($e));
        }
    }

    /**
     * رفع ملف نسخة احتياطية خارجي (.sql.gz أو .sql) واستعادته مع حماية الطوارئ
     * POST /api/backups/upload-restore
     * الصلاحية: backup.restore
     */
    public function uploadRestore(UploadRestoreBackupRequest $request): JsonResponse
    {
        try {
            $result = $this->backupService->restoreFromUpload($request->file('backup_file'));

            return response()->json([
                'success' => true,
                'message' => $result['message'] ?? 'تم رفع واستعادة النسخة الاحتياطية بنجاح تام.',
                'data'    => $result,
            ]);
        } catch (Throwable $e) {
            Log::error('فشلت عملية رفع واستعادة النسخة الاحتياطية: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $this->resolveErrorStatusCode($e));
        }
    }

    /**
     * حذف ملف نسخة احتياطية نهائياً من السيرفر
     * DELETE /api/backups
     * الصلاحية: backup.delete
     */
    public function destroy(BackupFileRequest $request): JsonResponse
    {
        try {
            $fileName = $request->safeFileName();
            $this->backupService->deleteBackup($fileName);

            return response()->json([
                'success' => true,
                'message' => 'تم حذف ملف النسخة الاحتياطية من السيرفر بنجاح.',
            ]);
        } catch (Throwable $e) {
            Log::error('فشل حذف ملف النسخة الاحتياطية: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $this->resolveErrorStatusCode($e));
        }
    }

    /**
     * تحديد رمز حالة HTTP الأنسب لنوع الخطأ
     */
    protected function resolveErrorStatusCode(Throwable $e): int
    {
        $message = $e->getMessage();

        if (str_contains($message, 'غير موجود')) {
            return 404;
        }

        if (str_contains($message, 'قيد التنفيذ حالياً')) {
            return 409;
        }

        return 500;
    }
}