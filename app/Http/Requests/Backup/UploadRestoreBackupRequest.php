<?php

declare(strict_types=1);

namespace App\Http\Requests\Backup;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class UploadRestoreBackupRequest extends FormRequest
{
    /**
     * التحقق من الصلاحيات يتم على مستوى المسار عبر Middleware (can:backup.restore)
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * قواعد التحقق لملف النسخة الاحتياطية المرفوع للاستعادة
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxSizeKb = (int) config('erp_backup.max_upload_size_kb', 512000);

        return [
            'backup_file' => [
                'required',
                'file',
                'max:' . $maxSizeKb,
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (!$value instanceof UploadedFile || !$value->isValid()) {
                        $fail('تعذر رفع ملف النسخة الاحتياطية أو أن الملف تالف.');
                        return;
                    }

                    if ((int) $value->getSize() <= 0) {
                        $fail('ملف النسخة الاحتياطية فارغ ولا يحتوي على أي بيانات.');
                        return;
                    }

                    $originalName = strtolower($value->getClientOriginalName());
                    $isSqlGz      = str_ends_with($originalName, '.sql.gz');
                    $isSql        = str_ends_with($originalName, '.sql');

                    if (!$isSqlGz && !$isSql) {
                        $fail('صيغة الملف غير مدعومة؛ يُسمح فقط بملفات .sql.gz أو .sql.');
                        return;
                    }

                    $realPath = $value->getRealPath();
                    if (!$realPath || !is_readable($realPath)) {
                        $fail('تعذر قراءة الملف المرفوع للتحقق من سلامته.');
                        return;
                    }

                    $handle = fopen($realPath, 'rb');
                    if ($handle === false) {
                        $fail('تعذر فتح الملف المرفوع للتحقق من محتواه.');
                        return;
                    }

                    $header = fread($handle, 16);
                    fclose($handle);

                    if ($header === false || $header === '') {
                        $fail('ملف النسخة الاحتياطية لا يحتوي على محتوى قابل للقراءة.');
                        return;
                    }

                    // التحقق من توقيع Gzip الحقيقي (Magic Bytes: 1F 8B) للملفات المضغوطة
                    if ($isSqlGz && !str_starts_with($header, "\x1f\x8b")) {
                        $fail('الملف المرفوع يحمل امتداد .sql.gz لكنه ليس ملف ضغط Gzip صالحاً.');
                        return;
                    }

                    // التأكد من أن ملف .sql ليس ملفاً تنفيذياً أو أرشيفاً مضغوطاً متنكراً
                    if ($isSql) {
                        $blockedSignatures = [
                            "\x50\x4b\x03\x04", // ZIP
                            "\x7fELF",          // Linux Binary
                            'MZ',               // Windows EXE/DLL
                            '<?php',            // PHP Script
                        ];

                        foreach ($blockedSignatures as $signature) {
                            if (str_starts_with($header, $signature)) {
                                $fail('محتوى الملف غير صالح كملف قاعدة بيانات SQL.');
                                return;
                            }
                        }
                    }
                },
            ],
        ];
    }

    /**
     * رسائل التحقق باللغة العربية
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        $maxSizeMb = round(((int) config('erp_backup.max_upload_size_kb', 512000)) / 1024, 0);

        return [
            'backup_file.required' => 'يرجى اختيار ملف النسخة الاحتياطية لرفعه.',
            'backup_file.file'     => 'المُدخل المرسل ليس ملفاً صالحاً.',
            'backup_file.max'      => "حجم ملف النسخة الاحتياطية يتجاوز الحد الأقصى المسموح به ({$maxSizeMb} ميجابايت).",
        ];
    }
}