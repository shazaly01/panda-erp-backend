<?php

declare(strict_types=1);

namespace App\Services;

use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Process\Process;
use Throwable;

class BackupService
{
    protected string $diskName;
    protected string $onlineDir;
    protected string $emergencyDir;
    protected string $tempPath;

    public function __construct()
    {
        $this->diskName     = (string) config('erp_backup.disk', 'backups');
        $this->onlineDir    = trim((string) config('erp_backup.online_dir', 'online'), '/\\');
        $this->emergencyDir = trim((string) config('erp_backup.emergency_dir', 'emergency'), '/\\');
        $this->tempPath     = (string) config('erp_backup.temp_path', storage_path('app' . DIRECTORY_SEPARATOR . 'backup-temp'));

        $this->ensureSystemEnvironment();
    }

    /**
     * إنشاء نسخة احتياطية جديدة لقاعدة البيانات بالضغط المتدفق المباشر
     *
     * @param bool $force تجاوز قفل معلق سابق إن وُجد
     * @return array<string, mixed>
     */
    public function generateBackup(bool $force = false): array
    {
        return $this->withLock(function (): array {
            $dbConfig = $this->getMysqlConnectionConfig();
            $dbName   = (string) $dbConfig['database'];

            $this->ensureDirectoriesExist();

            $timezone  = $this->getBackupTimezone();
            $timestamp = now($timezone)->format('Y-m-d_H\hi\ms\s');
            $fileName  = "{$dbName}_{$timestamp}.sql.gz";

            $tempGzPath = $this->tempPath . DIRECTORY_SEPARATOR . "dump_{$dbName}_{$timestamp}_" . bin2hex(random_bytes(4)) . '.sql.gz';
            $finalPath  = $this->getOnlineAbsolutePath($fileName);

            try {
                $this->streamDumpToGzip($dbConfig, $tempGzPath);

                $this->atomicMove($tempGzPath, $finalPath);

                $this->rotateBackups();

                $cloudSynced = $this->syncToCloud($fileName, $finalPath);

                $bytes = File::size($finalPath);

                return [
                    'success'      => true,
                    'filename'     => $fileName,
                    'size'         => $this->formatSize($bytes),
                    'bytes'        => $bytes,
                    'date'         => now($timezone)->format('Y-m-d H:i:s'),
                    'cloud_synced' => $cloudSynced,
                ];
            } catch (Throwable $e) {
                if (File::exists($tempGzPath)) {
                    File::delete($tempGzPath);
                }

                throw new Exception('فشل إنشاء النسخة الاحتياطية: ' . $e->getMessage(), 0, $e);
            }
        }, $force);
    }

    /**
     * استعادة قاعدة البيانات من ملف نسخة احتياطية محفوظة على السيرفر
     *
     * @return array<string, mixed>
     */
    public function restoreBackup(string $fileName): array
    {
        return $this->withLock(function () use ($fileName): array {
            $safeName = $this->assertOwnedBackupFileName($fileName);
            $source   = $this->getOnlineAbsolutePath($safeName);

            if (!File::exists($source)) {
                throw new Exception('ملف النسخة الاحتياطية المحدد غير موجود على السيرفر.');
            }

            return $this->executeProtectedRestore($source, true);
        });
    }

    /**
     * استعادة قاعدة البيانات من ملف نسخة احتياطية مرفوع من جهاز المستخدم (.sql.gz أو .sql)
     *
     * @return array<string, mixed>
     */
    public function restoreFromUpload(UploadedFile $uploadedFile): array
    {
        return $this->withLock(function () use ($uploadedFile): array {
            $this->ensureDirectoriesExist();

            $originalName = strtolower($uploadedFile->getClientOriginalName());
            $isGzipped    = str_ends_with($originalName, '.sql.gz');
            $extension    = $isGzipped ? 'sql.gz' : 'sql';

            $tempUploadPath = $this->tempPath . DIRECTORY_SEPARATOR . 'upload_' . bin2hex(random_bytes(8)) . '.' . $extension;

            try {
                if (!File::copy($uploadedFile->getRealPath(), $tempUploadPath)) {
                    throw new Exception('تعذر تجهيز ملف النسخة الاحتياطية المرفوع داخل المجلد المؤقت.');
                }

                return $this->executeProtectedRestore($tempUploadPath, $isGzipped);
            } finally {
                if (File::exists($tempUploadPath)) {
                    File::delete($tempUploadPath);
                }
            }
        });
    }

    /**
     * جلب قائمة النسخ الاحتياطية الخاصة بقاعدة البيانات الحالية مرتبة من الأحدث للأقدم
     *
     * @return array<int, array<string, mixed>>
     */
    public function getBackupsList(): array
    {
        $backups  = [];
        $dbName   = $this->getDatabaseName();
        $prefix   = "{$dbName}_";
        $timezone = $this->getBackupTimezone();
        $disk     = Storage::disk($this->diskName);

        if (!$disk->exists($this->onlineDir)) {
            return [];
        }

        foreach ($disk->files($this->onlineDir) as $relativePath) {
            $fileName = basename($relativePath);

            if (!str_ends_with($fileName, '.sql.gz') || !str_starts_with($fileName, $prefix)) {
                continue;
            }

            $bytes = $disk->size($relativePath);
            $mtime = $disk->lastModified($relativePath);

            $backups[] = [
                'name'  => $fileName,
                'size'  => $this->formatSize($bytes),
                'bytes' => $bytes,
                'date'  => now($timezone)->setTimestamp($mtime)->format('Y-m-d H:i:s'),
                '_ts'   => $mtime,
            ];
        }

        usort($backups, static fn (array $a, array $b): int => $b['_ts'] <=> $a['_ts']);

        return array_map(static function (array $item): array {
            unset($item['_ts']);
            return $item;
        }, $backups);
    }

    /**
     * توليد رابط تحميل موقّع ومؤقت (Relative Signed URL) يعمل بأمان خلف Nginx/HTTPS Proxy
     */
    public function generateDownloadUrl(string $fileName): string
    {
        $safeName = $this->assertOwnedBackupFileName($fileName);
        $fullPath = $this->getOnlineAbsolutePath($safeName);

        if (!File::exists($fullPath)) {
            throw new Exception('ملف النسخة الاحتياطية المطلوب غير موجود على السيرفر.');
        }

        $ttlMinutes = max(1, (int) config('erp_backup.download_url_ttl_minutes', 2));

        return URL::temporarySignedRoute(
            'backups.download',
            now()->addMinutes($ttlMinutes),
            ['file_name' => $safeName],
            false
        );
    }

    /**
     * جلب المسار الكامل لملف نسخة احتياطية صالحة بغرض التحميل
     */
    public function getDownloadFilePath(string $fileName): string
    {
        $safeName = $this->assertOwnedBackupFileName($fileName);
        $fullPath = $this->getOnlineAbsolutePath($safeName);

        if (!File::exists($fullPath)) {
            throw new Exception('الملف المطلوب غير موجود على السيرفر، قد يكون تم حذفه أثناء التدوير التلقائي.');
        }

        return $fullPath;
    }

    /**
     * حذف ملف نسخة احتياطية من السيرفر بشكل آمن
     */
    public function deleteBackup(string $fileName): bool
    {
        return $this->withLock(function () use ($fileName): bool {
            $safeName     = $this->assertOwnedBackupFileName($fileName);
            $relativePath = $this->onlineDir . '/' . $safeName;
            $disk         = Storage::disk($this->diskName);

            if (!$disk->exists($relativePath)) {
                throw new Exception('الملف المطلوب حذفه غير موجود على السيرفر.');
            }

            return $disk->delete($relativePath);
        });
    }

    /**
     * دورة الاستعادة المحمية: فحص مسبق -> نسخة طوارئ -> حذف الجداول -> استيراد -> تفريغ الكاش أو التراجع التلقائي
     *
     * @return array<string, mixed>
     */
    protected function executeProtectedRestore(string $sourcePath, bool $isGzipped): array
    {
        $dbConfig = $this->getMysqlConnectionConfig();
        $dbName   = (string) $dbConfig['database'];

        $this->ensureDirectoriesExist();

        $token         = bin2hex(random_bytes(6));
        $tempSqlFile   = $this->tempPath . DIRECTORY_SEPARATOR . "restore_{$dbName}_{$token}.sql";
        $emergencyFile = $this->getEmergencyAbsolutePath("EMERGENCY_ROLLBACK_{$dbName}_{$token}.sql.gz");

        $databaseTouched = false;

        try {
            // 1. فك الضغط أو نسخ ملف SQL والتحقق من سلامته قبل لمس قاعدة البيانات
            if ($isGzipped) {
                $this->gunzipFile($sourcePath, $tempSqlFile);
            } else {
                if (!File::copy($sourcePath, $tempSqlFile)) {
                    throw new Exception('تعذر نسخ ملف SQL إلى المجلد المؤقت.');
                }
            }

            $this->assertValidSqlFile($tempSqlFile);

            // 2. إنشاء نسخة طوارئ في المجلد المعزول قبل أي تغيير على قاعدة البيانات
            $this->streamDumpToGzip($dbConfig, $emergencyFile);

            // 3. مسح الجداول والـ Views الحالية ثم استيراد النسخة الجديدة
            $databaseTouched = true;
            $this->dropAllTables($dbName);

            try {
                $this->executeMysqlImport($dbConfig, $tempSqlFile);
            } catch (Throwable $cliException) {
                Log::warning('تعذر الاستيراد عبر أداة mysql CLI، جارٍ التحويل للاستيراد البديل عبر PDO: ' . $cliException->getMessage());
                $this->dropAllTables($dbName);
                $this->executePdoImport($tempSqlFile);
            }

            // 4. تنظيف الملفات المؤقتة ونسخة الطوارئ وتفريغ كاش الصلاحيات
            $this->safeDelete($tempSqlFile);
            $this->safeDelete($emergencyFile);
            $this->clearApplicationPermissionsCache();

            return [
                'success' => true,
                'message' => 'تمت استعادة قاعدة البيانات وتحديث صلاحيات النظام بنجاح تام.',
            ];
        } catch (Throwable $e) {
            $this->safeDelete($tempSqlFile);

            if ($databaseTouched && File::exists($emergencyFile)) {
                $this->rollbackEmergency($dbConfig, $emergencyFile);
                $this->clearApplicationPermissionsCache();

                throw new Exception(
                    'فشلت عملية الاستعادة لخطأ فني، وتم التراجع تلقائياً وإعادة النظام لحالته السليمة: ' . $e->getMessage(),
                    0,
                    $e
                );
            }

            $this->safeDelete($emergencyFile);

            throw new Exception('تعذرت الاستعادة قبل تعديل قاعدة البيانات: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * تفريغ قاعدة البيانات عبر mysqldump وضغطها لحظياً (Streaming) إلى ملف .sql.gz
     *
     * @param array<string, mixed> $dbConfig
     */
    protected function streamDumpToGzip(array $dbConfig, string $destinationGzPath): void
    {
        $systemEnv = $this->ensureSystemEnvironment();
        $dumpBin   = $this->getMysqldumpExecutable();
        $level     = max(1, min(9, (int) config('erp_backup.compression_level', 6)));
        $timeout   = max(60, (int) config('erp_backup.process_timeout', 600));

        $command = [
            $dumpBin,
            '-h', (string) ($dbConfig['host'] ?? '127.0.0.1'),
            '-P', (string) ($dbConfig['port'] ?? 3306),
            '-u', (string) $dbConfig['username'],
            '--single-transaction',
            '--skip-lock-tables',
            '--quick',
            '--default-character-set=utf8mb4',
            '--hex-blob',
            (string) $dbConfig['database'],
        ];

        $process = new Process($command, null, array_merge($systemEnv, [
            'MYSQL_PWD' => (string) ($dbConfig['password'] ?? ''),
        ]));

        $process->setTimeout($timeout);

        $gzHandle = gzopen($destinationGzPath, "wb{$level}");
        if ($gzHandle === false) {
            throw new Exception('تعذر فتح قناة الضغط لإنشاء ملف النسخة الاحتياطية.');
        }

        $bytesWritten = 0;
        $stderrBuffer = '';

        try {
            $process->run(function (string $type, string $buffer) use ($gzHandle, &$bytesWritten, &$stderrBuffer): void {
                if ($type === Process::OUT) {
                    $written = gzwrite($gzHandle, $buffer);
                    if ($written === false) {
                        throw new Exception('حدث خطأ أثناء كتابة بيانات النسخة المضغوطة على القرص.');
                    }
                    $bytesWritten += $written;
                } else {
                    $stderrBuffer .= $buffer;
                }
            });
        } finally {
            gzclose($gzHandle);
        }

        if (!$process->isSuccessful()) {
            $this->safeDelete($destinationGzPath);
            $errorDetail = trim($stderrBuffer) ?: trim($process->getErrorOutput());
            throw new Exception($errorDetail !== '' ? $errorDetail : 'أنهت أداة mysqldump التنفيذ برمز خطأ غير متوقع.');
        }

        if ($bytesWritten <= 0 || !File::exists($destinationGzPath) || File::size($destinationGzPath) <= 20) {
            $this->safeDelete($destinationGzPath);
            throw new Exception('نتج عن عملية التفريغ ملف نسخة احتياطية فارغ أو غير مكتمل.');
        }
    }

    /**
     * استيراد ملف SQL عبر أداة mysql CLI باستخدام قناة STDIN (آمن على Windows وLinux)
     *
     * @param array<string, mixed> $dbConfig
     */
    protected function executeMysqlImport(array $dbConfig, string $sqlFilePath): void
    {
        $systemEnv = $this->ensureSystemEnvironment();
        $mysqlBin  = $this->getMysqlExecutable();
        $timeout   = max(60, (int) config('erp_backup.process_timeout', 600));

        $command = [
            $mysqlBin,
            '-h', (string) ($dbConfig['host'] ?? '127.0.0.1'),
            '-P', (string) ($dbConfig['port'] ?? 3306),
            '-u', (string) $dbConfig['username'],
            '--default-character-set=utf8mb4',
            (string) $dbConfig['database'],
        ];

        $inputStream = fopen($sqlFilePath, 'rb');
        if ($inputStream === false) {
            throw new Exception('تعذر فتح ملف SQL المؤقت للاستيراد.');
        }

        try {
            $process = new Process($command, null, array_merge($systemEnv, [
                'MYSQL_PWD' => (string) ($dbConfig['password'] ?? ''),
            ]));

            $process->setTimeout($timeout);
            $process->setInput($inputStream);
            $process->run();

            if (!$process->isSuccessful()) {
                $error = trim($process->getErrorOutput());
                throw new Exception($error !== '' ? $error : 'فشل استيراد قاعدة البيانات عبر أداة mysql.');
            }
        } finally {
            fclose($inputStream);
        }
    }

    /**
     * استيراد بديل عبر PDO بمحلل نصي يراعي علامات الاقتباس والتعليقات لمنع تقطيع النصوص
     */
    protected function executePdoImport(string $sqlFilePath): void
    {
        $handle = fopen($sqlFilePath, 'rb');
        if ($handle === false) {
            throw new Exception('تعذر فتح ملف الاستيراد المؤقت عبر PDO.');
        }

        $pdo = DB::connection()->getPdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        $statement     = '';
        $inSingleQuote = false;
        $inDoubleQuote = false;
        $inBacktick    = false;
        $inBlockComment = false;

        try {
            while (($line = fgets($handle)) !== false) {
                $trimmed = ltrim($line);

                if (!$inSingleQuote && !$inDoubleQuote && !$inBacktick && !$inBlockComment) {
                    if ($trimmed === '' || str_starts_with($trimmed, '-- ') || str_starts_with($trimmed, "--\n") || str_starts_with($trimmed, "--\r") || str_starts_with($trimmed, '#')) {
                        continue;
                    }
                }

                $length = strlen($line);

                for ($i = 0; $i < $length; $i++) {
                    $char = $line[$i];
                    $next = ($i + 1 < $length) ? $line[$i + 1] : '';

                    if ($inBlockComment) {
                        $statement .= $char;
                        if ($char === '*' && $next === '/') {
                            $statement .= $next;
                            $i++;
                            $inBlockComment = false;
                        }
                        continue;
                    }

                    if (!$inSingleQuote && !$inDoubleQuote && !$inBacktick) {
                        if ($char === '/' && $next === '*') {
                            $inBlockComment = true;
                            $statement .= '/*';
                            $i++;
                            continue;
                        }

                        if ($char === ';') {
                            $query = trim($statement);
                            if ($query !== '') {
                                $pdo->exec($query);
                            }
                            $statement = '';
                            continue;
                        }
                    }

                    if ($char === '\\' && ($inSingleQuote || $inDoubleQuote) && $next !== '') {
                        $statement .= $char . $next;
                        $i++;
                        continue;
                    }

                    if ($char === "'" && !$inDoubleQuote && !$inBacktick) {
                        if ($inSingleQuote && $next === "'") {
                            $statement .= "''";
                            $i++;
                            continue;
                        }
                        $inSingleQuote = !$inSingleQuote;
                    } elseif ($char === '"' && !$inSingleQuote && !$inBacktick) {
                        if ($inDoubleQuote && $next === '"') {
                            $statement .= '""';
                            $i++;
                            continue;
                        }
                        $inDoubleQuote = !$inDoubleQuote;
                    } elseif ($char === '`' && !$inSingleQuote && !$inDoubleQuote) {
                        $inBacktick = !$inBacktick;
                    }

                    $statement .= $char;
                }
            }

            $remaining = trim($statement);
            if ($remaining !== '') {
                $pdo->exec($remaining);
            }
        } finally {
            try {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            } catch (Throwable) {
                // تجاهل في حال انقطاع الاتصال
            }
            fclose($handle);
        }
    }

    /**
     * فحص مبدئي لسلامة ملف SQL المستخرج قبل حذف أي جداول من قاعدة البيانات
     */
    protected function assertValidSqlFile(string $sqlFilePath): void
    {
        if (!File::exists($sqlFilePath) || File::size($sqlFilePath) < 32) {
            throw new Exception('ملف النسخة الاحتياطية فارغ أو تالف بعد فك الضغط.');
        }

        $handle = fopen($sqlFilePath, 'rb');
        if ($handle === false) {
            throw new Exception('تعذر قراءة ملف SQL للتحقق من سلامته.');
        }

        try {
            $sample = fread($handle, 65536);
        } finally {
            fclose($handle);
        }

        if ($sample === false || trim($sample) === '') {
            throw new Exception('ملف SQL لا يحتوي على بيانات صالحة.');
        }

        // التحقق من وجود ترويسات أو أوامر SQL قياسية (CREATE/INSERT/DROP/LOCK/SET/ALTER)
        if (!preg_match('/\b(CREATE\s+TABLE|INSERT\s+INTO|DROP\s+TABLE|ALTER\s+TABLE|LOCK\s+TABLES|SET\s+NAMES|SET\s+FOREIGN_KEY_CHECKS)\b/i', $sample)) {
            throw new Exception('محتوى الملف لا يبدو كنسخة احتياطية صالحة لقاعدة بيانات MySQL.');
        }
    }

    /**
     * حذف كافة الجداول والـ Views في قاعدة البيانات الحالية بطريقة متوافقة مع حساسية الأحرف في Windows وLinux
     */
    protected function dropAllTables(string $dbName): void
    {
        $tables = DB::select('SHOW FULL TABLES');

        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            foreach ($tables as $row) {
                $values = array_values((array) $row);
                $name   = (string) ($values[0] ?? '');
                $type   = strtoupper((string) ($values[1] ?? 'BASE TABLE'));

                if ($name === '') {
                    continue;
                }

                $escapedName = str_replace('`', '``', $name);

                if ($type === 'VIEW') {
                    DB::statement("DROP VIEW IF EXISTS `{$escapedName}`");
                } else {
                    DB::statement("DROP TABLE IF EXISTS `{$escapedName}`");
                }
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * التراجع التلقائي واستعادة نسخة الطوارئ في حال فشل الاستعادة الأساسية
     *
     * @param array<string, mixed> $dbConfig
     */
    protected function rollbackEmergency(array $dbConfig, string $emergencyFile): void
    {
        $dbName           = (string) $dbConfig['database'];
        $tempEmergencySql = $this->tempPath . DIRECTORY_SEPARATOR . 'rollback_' . bin2hex(random_bytes(6)) . '.sql';

        try {
            $this->gunzipFile($emergencyFile, $tempEmergencySql);
            $this->dropAllTables($dbName);

            try {
                $this->executeMysqlImport($dbConfig, $tempEmergencySql);
            } catch (Throwable) {
                $this->dropAllTables($dbName);
                $this->executePdoImport($tempEmergencySql);
            }

            $this->safeDelete($tempEmergencySql);
            $this->safeDelete($emergencyFile);
        } catch (Throwable $criticalError) {
            $this->safeDelete($tempEmergencySql);

            Log::critical("فشل حرج: تعذر استعادة نسخة الطوارئ التلقائية لقاعدة البيانات {$dbName}! ملف الطوارئ محفوظ في: {$emergencyFile}. التفاصيل: " . $criticalError->getMessage());
        }
    }

    /**
     * تدوير وحذف النسخ المحلية القديمة الزائدة عن الحد المسموح (الافتراضي 50 نسخة)
     */
    protected function rotateBackups(): void
    {
        $retention = max(1, (int) config('erp_backup.retention_count', 50));
        $disk      = Storage::disk($this->diskName);

        if (!$disk->exists($this->onlineDir)) {
            return;
        }

        $dbName      = $this->getDatabaseName();
        $prefix      = "{$dbName}_";
        $backupFiles = [];

        foreach ($disk->files($this->onlineDir) as $relativePath) {
            $fileName = basename($relativePath);

            if (str_ends_with($fileName, '.sql.gz') && str_starts_with($fileName, $prefix)) {
                $backupFiles[] = [
                    'path'  => $relativePath,
                    'mtime' => $disk->lastModified($relativePath),
                ];
            }
        }

        usort($backupFiles, static fn (array $a, array $b): int => $b['mtime'] <=> $a['mtime']);

        if (count($backupFiles) > $retention) {
            foreach (array_slice($backupFiles, $retention) as $oldFile) {
                $disk->delete($oldFile['path']);
            }
        }
    }

    /**
     * مزامنة صامتة إلى القرص السحابي الخارجي (إن كان مفعلاً في الإعدادات) دون التأثير على النسخ المحلي
     */
    protected function syncToCloud(string $fileName, string $localAbsolutePath): bool
    {
        if (!config('erp_backup.cloud.enabled', false)) {
            return false;
        }

        $cloudDiskName = (string) config('erp_backup.cloud.disk', 's3');
        $prefix        = trim((string) config('erp_backup.cloud.path_prefix', 'backups'), '/\\');
        $dbName        = $this->getDatabaseName();
        $remoteDir     = ($prefix !== '' ? "{$prefix}/" : '') . $dbName;
        $remotePath    = "{$remoteDir}/{$fileName}";

        $stream = fopen($localAbsolutePath, 'rb');
        if ($stream === false) {
            Log::error("تعذر فتح ملف النسخة الاحتياطية لرفعه سحابياً: {$fileName}");
            return false;
        }

        try {
            $cloudDisk = Storage::disk($cloudDiskName);
            $uploaded  = $cloudDisk->writeStream($remotePath, $stream);

            if ($uploaded) {
                $this->rotateCloudBackups($cloudDiskName, $remoteDir);
            }

            return (bool) $uploaded;
        } catch (Throwable $e) {
            Log::error("فشلت المزامنة السحابية للنسخة {$fileName} (النسخة المحلية سليمة): " . $e->getMessage());
            return false;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * تدوير النسخ السحابية القديمة على القرص الخارجي
     */
    protected function rotateCloudBackups(string $cloudDiskName, string $remoteDir): void
    {
        $retention = max(1, (int) config('erp_backup.cloud.retention_count', 30));
        $cloudDisk = Storage::disk($cloudDiskName);
        $dbName    = $this->getDatabaseName();
        $prefix    = "{$dbName}_";

        $files = [];
        foreach ($cloudDisk->files($remoteDir) as $path) {
            $name = basename($path);
            if (str_ends_with($name, '.sql.gz') && str_starts_with($name, $prefix)) {
                $files[] = [
                    'path'  => $path,
                    'mtime' => $cloudDisk->lastModified($path),
                ];
            }
        }

        usort($files, static fn (array $a, array $b): int => $b['mtime'] <=> $a['mtime']);

        if (count($files) > $retention) {
            foreach (array_slice($files, $retention) as $old) {
                $cloudDisk->delete($old['path']);
            }
        }
    }

    /**
     * فك ضغط ملف Gzip بأمان مع التحقق من عدم وجود أخطاء قراءة أو كتابة
     */
    protected function gunzipFile(string $source, string $destination): void
    {
        $fpIn = gzopen($source, 'rb');
        if ($fpIn === false) {
            throw new Exception('تعذر فتح ملف النسخة الاحتياطية المضغوط؛ قد يكون الملف تالفاً.');
        }

        $fpOut = fopen($destination, 'wb');
        if ($fpOut === false) {
            gzclose($fpIn);
            throw new Exception('تعذر إنشاء الملف المؤقت لفك ضغط النسخة الاحتياطية.');
        }

        $totalBytes = 0;

        try {
            while (!gzeof($fpIn)) {
                $chunk = gzread($fpIn, 1024 * 512);
                if ($chunk === false) {
                    throw new Exception('ملف النسخة المضغوط تالف أثناء فك الضغط.');
                }

                if ($chunk !== '') {
                    $written = fwrite($fpOut, $chunk);
                    if ($written === false) {
                        throw new Exception('تعذر كتابة البيانات أثناء فك الضغط (تحقق من المساحة الحرة على القرص).');
                    }
                    $totalBytes += $written;
                }
            }
        } finally {
            fclose($fpOut);
            gzclose($fpIn);
        }

        if ($totalBytes <= 0) {
            $this->safeDelete($destination);
            throw new Exception('لم ينتج أي محتوى بعد فك ضغط ملف النسخة الاحتياطية.');
        }
    }

    /**
     * تنفيذ أي عملية حرجة داخل قفل ذري موحد (Cache::lock) لكل قاعدة بيانات
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    protected function withLock(callable $callback, bool $force = false): mixed
    {
        $dbName      = $this->getDatabaseName();
        $lockKey     = "erp_backup_lock_{$dbName}";
        $lockSeconds = max(60, (int) config('erp_backup.lock_seconds', 3600));
        $lock        = Cache::lock($lockKey, $lockSeconds);

        if ($force) {
            $lock->forceRelease();
        }

        if (!$lock->get()) {
            throw new Exception('توجد عملية نسخ احتياطي أو استعادة أخرى قيد التنفيذ حالياً؛ يرجى الانتظار حتى اكتمالها.');
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /**
     * التحقق من ملكية اسم ملف النسخة لقاعدة البيانات الحالية ومنع Path Traversal
     */
    protected function assertOwnedBackupFileName(string $fileName): string
    {
        $safeName = basename($fileName);
        $dbName   = $this->getDatabaseName();
        $prefix   = "{$dbName}_";

        if (
            $safeName !== $fileName ||
            !str_ends_with($safeName, '.sql.gz') ||
            !str_starts_with($safeName, $prefix)
        ) {
            throw new Exception('اسم ملف النسخة الاحتياطية غير صالح أو لا يخص قاعدة البيانات الحالية.');
        }

        return $safeName;
    }

    /**
     * التحقق من أن الاتصال الافتراضي هو MySQL/MariaDB وإرجاع إعداداته
     *
     * @return array<string, mixed>
     */
    protected function getMysqlConnectionConfig(): array
    {
        $connection = (string) config('database.default');
        $dbConfig   = config("database.connections.{$connection}");

        if (!is_array($dbConfig) || !in_array($dbConfig['driver'] ?? '', ['mysql', 'mariadb'], true)) {
            throw new Exception('خدمة النسخ الاحتياطي مخصصة لقواعد بيانات MySQL وMariaDB فقط.');
        }

        if (empty($dbConfig['database'])) {
            throw new Exception('اسم قاعدة البيانات غير مضبوط في إعدادات النظام.');
        }

        return $dbConfig;
    }

    /**
     * كشف معماري ديناميكي لمسار أدوات MySQL (Config -> Portable -> WAMP -> System PATH)
     */
    protected function getBinaryPath(): ?string
    {
        $configuredPath = config('erp_backup.mysql_binary_path');
        if (is_string($configuredPath) && $configuredPath !== '' && File::isDirectory($configuredPath)) {
            return realpath($configuredPath) ?: $configuredPath;
        }

        $dumpExeName = PHP_OS_FAMILY === 'Windows' ? 'mysqldump.exe' : 'mysqldump';

        $portablePath = dirname(base_path()) . DIRECTORY_SEPARATOR . 'server' . DIRECTORY_SEPARATOR . 'mysql' . DIRECTORY_SEPARATOR . 'bin';
        if (File::isDirectory($portablePath) && File::exists($portablePath . DIRECTORY_SEPARATOR . $dumpExeName)) {
            return realpath($portablePath) ?: $portablePath;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $wampMysqlRoot = 'C:\wamp64\bin\mysql';
            if (File::isDirectory($wampMysqlRoot)) {
                $versions = File::directories($wampMysqlRoot);
                if (!empty($versions)) {
                    rsort($versions);
                    foreach ($versions as $versionDir) {
                        $wampBin = $versionDir . DIRECTORY_SEPARATOR . 'bin';
                        if (File::exists($wampBin . DIRECTORY_SEPARATOR . 'mysqldump.exe')) {
                            return realpath($wampBin) ?: $wampBin;
                        }
                    }
                }
            }
        }

        return null;
    }

    protected function getMysqldumpExecutable(): string
    {
        $binPath = $this->getBinaryPath();
        if ($binPath !== null) {
            $exe = $binPath . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'mysqldump.exe' : 'mysqldump');
            if (File::exists($exe)) {
                return $exe;
            }
        }

        return 'mysqldump';
    }

    protected function getMysqlExecutable(): string
    {
        $binPath = $this->getBinaryPath();
        if ($binPath !== null) {
            $exe = $binPath . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'mysql.exe' : 'mysql');
            if (File::exists($exe)) {
                return $exe;
            }
        }

        return 'mysql';
    }

    /**
     * تأمين متغيرات بيئة Windows لمنع أخطاء Winsock 10106 في العمليات الفرعية
     *
     * @return array<string, string>
     */
    protected function ensureSystemEnvironment(): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return [];
        }

        $systemRoot = getenv('SystemRoot') ?: (getenv('windir') ?: 'C:\Windows');
        $windir     = getenv('windir') ?: $systemRoot;
        $path       = getenv('PATH') ?: "{$systemRoot}\\system32;{$systemRoot};{$systemRoot}\\System32\\Wbem";
        $temp       = getenv('TEMP') ?: (getenv('TMP') ?: "{$systemRoot}\\Temp");

        if ($binPath = $this->getBinaryPath()) {
            if (!str_contains(strtolower($path), strtolower($binPath))) {
                $path = "{$binPath};{$path}";
            }
        }

        $envVars = [
            'SystemRoot'  => $systemRoot,
            'SYSTEMROOT'  => $systemRoot,
            'windir'      => $windir,
            'WINDIR'      => $windir,
            'PATH'        => $path,
            'TEMP'        => $temp,
            'TMP'         => $temp,
            'SystemDrive' => getenv('SystemDrive') ?: 'C:',
            'ComSpec'     => getenv('ComSpec') ?: "{$systemRoot}\\system32\\cmd.exe",
        ];

        foreach ($envVars as $key => $value) {
            $_ENV[$key]    = $value;
            $_SERVER[$key] = $value;
            putenv("{$key}={$value}");
        }

        return $envVars;
    }

    protected function ensureDirectoriesExist(): void
    {
        $disk = Storage::disk($this->diskName);

        foreach ([$this->onlineDir, $this->emergencyDir] as $dir) {
            if (!$disk->exists($dir)) {
                $disk->makeDirectory($dir);
            }
        }

        if (!File::exists($this->tempPath)) {
            File::makeDirectory($this->tempPath, 0775, true, true);
        }
    }

    protected function atomicMove(string $source, string $destination): void
    {
        if (@rename($source, $destination)) {
            return;
        }

        if (!File::move($source, $destination)) {
            throw new Exception('تعذر نقل ملف النسخة الاحتياطية من المجلد المؤقت إلى مجلد التخزين الدائم.');
        }
    }

    protected function clearApplicationPermissionsCache(): void
    {
        try {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        } catch (Throwable $e) {
            Log::warning('تعذر تفريغ كاش الصلاحيات بعد الاستعادة: ' . $e->getMessage());
        }
    }

    protected function getOnlineAbsolutePath(string $fileName): string
    {
        return Storage::disk($this->diskName)->path($this->onlineDir . '/' . $fileName);
    }

    protected function getEmergencyAbsolutePath(string $fileName): string
    {
        return Storage::disk($this->diskName)->path($this->emergencyDir . '/' . $fileName);
    }

    protected function getDatabaseName(): string
    {
        $connection = (string) config('database.default');
        return (string) (config("database.connections.{$connection}.database") ?? 'database');
    }

    protected function getBackupTimezone(): string
    {
        return (string) config('erp_backup.timezone', config('app.timezone', 'UTC'));
    }

    protected function safeDelete(string $path): void
    {
        if ($path !== '' && File::exists($path)) {
            @File::delete($path);
        }
    }

    protected function formatSize(int|float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $size  = (float) $bytes;

        for ($i = 0; $size >= 1024 && $i < count($units) - 1; $i++) {
            $size /= 1024;
        }

        return round($size, 2) . ' ' . $units[$i];
    }
}