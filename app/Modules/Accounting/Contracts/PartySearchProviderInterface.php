<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Contracts;

use App\Modules\Accounting\DTO\PartySearchResult;

interface PartySearchProviderInterface
{
    /**
     * سياقات البحث المدعومة: تحدد ترتيب الأنواع وما يُستبعد من الحسابات
     */
    public const CONTEXT_ANY = 'any';
    public const CONTEXT_RECEIPT = 'receipt';     // سند قبض
    public const CONTEXT_PAYMENT = 'payment';     // سند صرف
    public const CONTEXT_JOURNAL = 'journal';     // قيد يومية / ميزانية
    public const CONTEXT_STATEMENT = 'statement'; // كشف حساب

    /**
     * المفتاح الفريد للمزوّد (مثل: account, warehouse, employee)
     */
    public function getKey(): string;

    /**
     * الاسم التوضيحي للنوع باللغة العربية
     */
    public function getLabel(): string;

    /**
     * تنفيذ استعلام البحث وإرجاع النتائج بالعقد الموحد
     *
     * @param string $query نص البحث
     * @param int $limit الحد الأقصى للنتائج
     * @param string $context سياق البحث (أحد ثوابت CONTEXT_*)
     * @return array<int, PartySearchResult>
     */
    public function search(string $query, int $limit = 10, string $context = self::CONTEXT_ANY): array;
}
