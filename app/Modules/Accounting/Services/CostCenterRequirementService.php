<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\DTO\JournalEntryDetailDto;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use Illuminate\Validation\ValidationException;

/**
 * إلزام مركز التكلفة على الحسابات المُعلَّمة بـ requires_cost_center عند الترحيل.
 * العلامة تُورث للأبناء: تعليم حساب أب (مثل المصروفات التشغيلية) يُلزم كل حساباته التفصيلية.
 * المسودات لا تُفحص لأنها قد تكون غير مكتملة؛ الفحص يتم لحظة الترحيل أو تحديث قيد مُرحّل.
 */
class CostCenterRequirementService
{
    /** @var array<int, true>|null */
    protected ?array $requiredAccountIds = null;

    /**
     * معرّفات الحسابات التي تتطلب مركز تكلفة (بعلامتها أو بعلامة أي حساب أب لها)
     *
     * @return array<int, true>
     */
    public function requiredAccountIds(): array
    {
        if ($this->requiredAccountIds !== null) {
            return $this->requiredAccountIds;
        }

        $required = [];

        // الترتيب الشجري يضمن معالجة الأب قبل أبنائه
        foreach (Account::defaultOrder()->get(['id', 'parent_id', 'requires_cost_center', '_lft']) as $account) {
            $inherited = $account->parent_id !== null && isset($required[(int) $account->parent_id]);

            if ($account->requires_cost_center || $inherited) {
                $required[(int) $account->id] = true;
            }
        }

        return $this->requiredAccountIds = $required;
    }

    public function requiresCostCenter(int $accountId): bool
    {
        return isset($this->requiredAccountIds()[$accountId]);
    }

    /**
     * تحميل مركز تكلفة المستند على سطوره التي تمس قائمة الدخل (إيرادات/مصروفات) أو تتطلب مركزاً،
     * دون المساس بسطر له مركز صريح، وتبقى بقية حسابات الميزانية (المخزون، الموردين، الضرائب) بلا مركز
     *
     * @param array<int, JournalEntryDetailDto> $details
     * @return array<int, JournalEntryDetailDto>
     */
    public function assignToDocumentLines(array $details, ?int $costCenterId): array
    {
        if ($costCenterId === null || $details === []) {
            return $details;
        }

        $accountIds = array_values(array_unique(array_map(fn (JournalEntryDetailDto $d): int => $d->account_id, $details)));
        $profitLoss = Account::whereIn('id', $accountIds)
            ->whereIn('type', [AccountType::REVENUE->value, AccountType::EXPENSE->value])
            ->pluck('id')
            ->flip()
            ->all();

        return array_map(
            fn (JournalEntryDetailDto $detail): JournalEntryDetailDto => $detail->cost_center_id === null
                && (isset($profitLoss[$detail->account_id]) || $this->requiresCostCenter($detail->account_id))
                    ? $detail->withCostCenter($costCenterId)
                    : $detail,
            $details
        );
    }

    /**
     * رفض الترحيل إن وُجد سطر بمبلغ على حساب يتطلب مركز تكلفة بلا مركز
     *
     * @param iterable<object{account_id: int|string, cost_center_id: int|string|null, debit: mixed, credit: mixed}> $lines
     *        سطور القيد (JournalEntryDetailDto أو JournalEntryDetail)
     */
    public function assertLines(iterable $lines): void
    {
        $required = $this->requiredAccountIds();
        if ($required === []) {
            return;
        }

        $missing = [];
        foreach ($lines as $line) {
            $accountId = (int) $line->account_id;
            $hasAmount = abs((float) $line->debit) + abs((float) $line->credit) > 0.0001;

            if ($hasAmount && isset($required[$accountId]) && empty($line->cost_center_id)) {
                $missing[$accountId] = true;
            }
        }

        if ($missing === []) {
            return;
        }

        $accounts = Account::whereIn('id', array_keys($missing))
            ->orderBy('code')
            ->get(['code', 'name'])
            ->map(fn (Account $account): string => "{$account->code} - {$account->name}")
            ->implode('، ');

        throw ValidationException::withMessages([
            'cost_center_id' => ["لا يمكن الترحيل: الحسابات التالية تتطلب تحديد مركز تكلفة على سطورها: ({$accounts})."],
        ]);
    }
}
