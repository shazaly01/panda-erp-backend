<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Contracts;

/**
 * مستند يُسدَّد بسطور السندات (reference_type / reference_id) ويعيد احتساب المسدد منه بنفسه.
 * يُستدعى بعد كل ترحيل أو تعديل أو إلغاء أو حذف لسند يشير إليه، داخل نفس المعاملة:
 * رمي استثناء يُلغي عملية السند كاملة.
 */
interface VoucherSettleable
{
    /**
     * إعادة احتساب المسدد من سطور السندات المرحّلة الحالية
     */
    public function refreshVoucherSettlement(): void;

    /**
     * وصف المستند في شاشة السند
     */
    public function settlementLabel(): string;
}
