<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers\Concerns;

use Closure;
use Exception;
use Illuminate\Validation\ValidationException;

/**
 * خدمات السندات والقيود ترفض العملية برسالة عربية داخل Exception عام (رصيد غير كافٍ، توجيه ناقص...).
 * نعرض هذه الرسالة وحدها للمستخدم كخطأ تحقق، وأي خطأ من نوع آخر يمر كما هو.
 */
trait ReportsAccountingErrors
{
    /**
     * @template T
     * @param Closure(): T $action
     * @return T
     */
    protected function accounting(Closure $action): mixed
    {
        try {
            return $action();
        } catch (Exception $e) {
            if ($e::class !== Exception::class) {
                throw $e;
            }

            throw ValidationException::withMessages(['accounting' => [$e->getMessage()]]);
        }
    }
}
