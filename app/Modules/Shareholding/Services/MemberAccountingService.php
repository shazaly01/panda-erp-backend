<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Services;

use App\Modules\Accounting\DTO\JournalEntryDetailDto;
use App\Modules\Accounting\Enums\EntrySource;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\AccountMappingService;
use App\Modules\Accounting\Services\DocumentPostingService;
use App\Modules\Accounting\Services\Subledger\SubledgerService;
use App\Modules\Shareholding\Models\Member;

/**
 * كل ما يُسجَّل للمساهمين في الحسابات يمر من هنا: القيود والسندات وأرصدة الأعضاء
 */
class MemberAccountingService
{
    public function __construct(
        protected DocumentPostingService $posting,
        protected AccountMappingService $mappings,
        protected SubledgerService $subledger
    ) {}

    public function accountId(string $key): int
    {
        return $this->mappings->getAccountId("shareholding_{$key}");
    }

    public function retainedEarningsAccountId(): int
    {
        return $this->mappings->getAccountId('equity_retained_earnings');
    }

    public function balance(SubledgerType $role, Member $member): float
    {
        return round($this->subledger->balance($role, $member->id), 2);
    }

    /**
     * ما على العضو للمنشأة كعميل أو كموظف (إن كان مربوطاً بأيهما)
     */
    public function debts(Member $member): float
    {
        $debts = 0.0;

        if ($member->partner_id) {
            $debts += max(0.0, $this->subledger->balance(SubledgerType::Receivable, (int) $member->partner_id));
        }

        if ($member->employee_id) {
            $debts += max(0.0, $this->subledger->balance(SubledgerType::EmployeeAdvance, (int) $member->employee_id));
        }

        return round($debts, 2);
    }

    /**
     * سطر قيد على حساب عام أو باسم عضو. المبلغ الموجب مدين والسالب دائن.
     */
    public function line(int $accountId, float $amount, string $description, ?int $memberId = null): JournalEntryDetailDto
    {
        return $this->posting->line($accountId, $amount, $description, Member::class, $memberId);
    }

    /**
     * @param array<int, JournalEntryDetailDto> $lines
     */
    public function post(
        string $date,
        string $description,
        array $lines,
        string $referenceType,
        ?int $referenceId,
        EntrySource $source = EntrySource::Shareholding
    ): JournalEntry {
        return $this->posting->post($date, $description, $lines, $source, $referenceType, $referenceId);
    }

    /**
     * قيد عكسي مطابق لقيد مُرحّل
     */
    public function reverse(JournalEntry $entry, string $date, string $description, string $referenceType, int $referenceId): JournalEntry
    {
        return $this->posting->reverse($entry, $date, $description, EntrySource::Shareholding, $referenceType, $referenceId);
    }

    /**
     * سند قبض أو صرف مُرحّل بالعملة الأساسية
     *
     * @param array{date: string, box_id?: ?int, bank_account_id?: ?int, branch_id?: ?int, paper_ref?: ?string, bank_ref_number?: ?string} $payment
     * @param array<int, array<string, mixed>> $lines
     */
    public function voucher(VoucherType $type, array $payment, string $payee, string $description, array $lines): Voucher
    {
        return $this->posting->voucher($type, $payment, $payee, $description, $lines);
    }
}
