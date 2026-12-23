<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services\Subledger;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Services\AccountMappingService;
use App\Modules\Core\Models\Partner;
use RuntimeException;
use Throwable;

/**
 * المصدر الوحيد لتحديد حساب الذمم الخاص بالشريك:
 * حساب الشريك الخاص إن وُجد، وإلا الحساب العام من الربط المحاسبي، وإلا الكود الافتراضي في الدليل.
 * تستخدمه قيود المبيعات والمشتريات ومحرك البحث معاً فلا يختلف الحساب بين شاشة وأخرى.
 */
class PartnerAccountResolver
{
    private const RECEIVABLE_KEY = 'sales_receivables';
    private const RECEIVABLE_DEFAULT_CODE = '11201';
    private const PAYABLE_KEY = 'purchases_payable';
    private const PAYABLE_DEFAULT_CODE = '21101';

    public function __construct(
        protected AccountMappingService $accountMappingService
    ) {}

    public function receivableAccountId(?Partner $partner, ?int $branchId = null): int
    {
        return $this->tryReceivableAccountId($partner, $branchId)
            ?? throw new RuntimeException('تعذر تحديد حساب ذمم العملاء: لم يُضبط التوجيه المحاسبي [sales_receivables] ولا يوجد الحساب الافتراضي [11201].');
    }

    public function payableAccountId(?Partner $partner, ?int $branchId = null): int
    {
        return $this->tryPayableAccountId($partner, $branchId)
            ?? throw new RuntimeException('تعذر تحديد حساب ذمم الموردين: لم يُضبط التوجيه المحاسبي [purchases_payable] ولا يوجد الحساب الافتراضي [21101].');
    }

    public function tryReceivableAccountId(?Partner $partner, ?int $branchId = null): ?int
    {
        return $this->resolve($partner?->receivable_account_id, self::RECEIVABLE_KEY, self::RECEIVABLE_DEFAULT_CODE, $branchId);
    }

    public function tryPayableAccountId(?Partner $partner, ?int $branchId = null): ?int
    {
        return $this->resolve($partner?->payable_account_id, self::PAYABLE_KEY, self::PAYABLE_DEFAULT_CODE, $branchId);
    }

    protected function resolve(?int $partnerAccountId, string $mappingKey, string $defaultCode, ?int $branchId): ?int
    {
        if ($partnerAccountId && Account::whereKey($partnerAccountId)->exists()) {
            return (int) $partnerAccountId;
        }

        try {
            $mappedId = $this->accountMappingService->getAccountId($mappingKey, $branchId);
            if ($mappedId) {
                return (int) $mappedId;
            }
        } catch (Throwable) {
            // التوجيه غير مضبوط: الانتقال للكود الافتراضي في الدليل
        }

        $fallbackId = Account::where('code', $defaultCode)->value('id');

        return $fallbackId ? (int) $fallbackId : null;
    }
}
