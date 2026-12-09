<?php

declare(strict_types=1);

namespace App\Http\Requests\Backup;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

class BackupFileRequest extends FormRequest
{
    /**
     * التحقق من الصلاحيات يتم على مستوى المسارات عبر Middleware (can:backup.* / signed)
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * قواعد التحقق الصارمة لاسم ملف النسخة الاحتياطية
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'file_name' => [
                'required',
                'string',
                'max:255',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (!is_string($value)) {
                        $fail('اسم ملف النسخة الاحتياطية غير صالح.');
                        return;
                    }

                    // منع أي محاولة لتنقل المسارات (Path Traversal) أو محارف غير مسموحة
                    if (
                        str_contains($value, '/') ||
                        str_contains($value, '\\') ||
                        str_contains($value, '..') ||
                        $value !== basename($value)
                    ) {
                        $fail('اسم الملف يحتوي على رموز أو مسارات غير مسموح بها.');
                        return;
                    }

                    // التحقق من النمط الصارم لاسم ملف النسخة المضغوطة
                    if (!preg_match('/^[A-Za-z0-9_.\-]+\.sql\.gz$/', $value)) {
                        $fail('صيغة اسم ملف النسخة الاحتياطية غير صحيحة؛ يجب أن ينتهي بـ .sql.gz.');
                        return;
                    }

                    // منع الوصول اليدوي إلى ملفات الطوارئ الداخلية
                    if (str_starts_with(strtoupper($value), 'EMERGENCY_ROLLBACK_')) {
                        $fail('لا يمكن تنفيذ عمليات مباشرة على ملفات الطوارئ الداخلية للنظام.');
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
        return [
            'file_name.required' => 'يجب تحديد اسم ملف النسخة الاحتياطية.',
            'file_name.string'   => 'اسم ملف النسخة الاحتياطية يجب أن يكون نصاً صالحاً.',
            'file_name.max'      => 'اسم ملف النسخة الاحتياطية طويل جداً.',
        ];
    }

    /**
     * إرجاع اسم الملف بعد التنقية الكاملة
     */
    public function safeFileName(): string
    {
        return basename((string) $this->validated('file_name'));
    }
}