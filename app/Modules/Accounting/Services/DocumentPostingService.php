<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\DTO\JournalEntryDetailDto;
use App\Modules\Accounting\DTO\JournalEntryDto;
use App\Modules\Accounting\Enums\EntrySource;
use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Voucher;
use Illuminate\Validation\ValidationException;

/**
 * قيود وسندات تُنشئها الموديولات من مستنداتها بالعملة الأساسية، مُرحّلة مباشرة
 */
class DocumentPostingService
{
    public function __construct(
        protected JournalEntryService $journal,
        protected VoucherService $vouchers
    ) {}

    /**
     * سطر قيد: المبلغ الموجب مدين والسالب دائن
     *
     * @param class-string|null $partyType
     */
    public function line(
        int $accountId,
        float $amount,
        string $description,
        ?string $partyType = null,
        ?int $partyId = null,
        ?int $costCenterId = null
    ): JournalEntryDetailDto {
        return new JournalEntryDetailDto(
            account_id: $accountId,
            debit: $amount > 0 ? round($amount, 2) : 0.0,
            credit: $amount < 0 ? round(-$amount, 2) : 0.0,
            cost_center_id: $costCenterId,
            description: $description,
            party_type: $partyId !== null ? $partyType : null,
            party_id: $partyId !== null ? (string) $partyId : null,
        );
    }

    /**
     * @param array<int, JournalEntryDetailDto> $lines السطور الصفرية تُستبعد
     */
    public function post(string $date, string $description, array $lines, EntrySource $source, string $referenceType, ?int $referenceId): JournalEntry
    {
        $entry = $this->journal->createEntry(new JournalEntryDto(
            date: $date,
            details: array_values(array_filter($lines, fn (JournalEntryDetailDto $l): bool => $l->debit > 0 || $l->credit > 0)),
            description: $description,
            currency_id: $this->baseCurrencyId(),
            source: $source->value,
            reference_type: $referenceType,
            reference_id: $referenceId,
        ));

        return $this->journal->postEntry($entry);
    }

    /**
     * قيد عكسي مطابق لقيد مُرحّل
     */
    public function reverse(JournalEntry $entry, string $date, string $description, EntrySource $source, string $referenceType, int $referenceId): JournalEntry
    {
        $lines = $entry->details()->get()->map(fn ($line): JournalEntryDetailDto => new JournalEntryDetailDto(
            account_id: (int) $line->account_id,
            debit: (float) $line->credit,
            credit: (float) $line->debit,
            cost_center_id: $line->cost_center_id ? (int) $line->cost_center_id : null,
            description: $description,
            party_type: $line->party_type,
            party_id: $line->party_id !== null ? (string) $line->party_id : null,
        ))->all();

        return $this->post($date, $description, $lines, $source, $referenceType, $referenceId);
    }

    /**
     * سند قبض أو صرف مُرحّل
     *
     * @param array{date: string, box_id?: ?int, bank_account_id?: ?int, branch_id?: ?int, paper_ref?: ?string, bank_ref_number?: ?string} $payment
     * @param array<int, array<string, mixed>> $lines
     */
    public function voucher(VoucherType $type, array $payment, string $payee, string $description, array $lines): Voucher
    {
        $voucher = $this->vouchers->createVoucher([
            'type'            => $type,
            'date'            => $payment['date'],
            'payee_name'      => $payee,
            'description'     => $description,
            'branch_id'       => $payment['branch_id'] ?? null,
            'box_id'          => $payment['box_id'] ?? null,
            'bank_account_id' => $payment['bank_account_id'] ?? null,
            'paper_ref'       => $payment['paper_ref'] ?? null,
            'bank_ref_number' => $payment['bank_ref_number'] ?? null,
            'currency_id'     => $this->baseCurrencyId(),
            'exchange_rate'   => 1.0,
            'amount'          => round(array_sum(array_column($lines, 'amount')), 2),
            'details'         => $lines,
        ]);

        return $this->vouchers->postVoucher($voucher);
    }

    protected function baseCurrencyId(): int
    {
        $id = Currency::query()->where('is_base', true)->value('id');

        if ($id === null) {
            throw ValidationException::withMessages([
                'currency' => ['حدّد العملة الأساسية للنظام أولاً.'],
            ]);
        }

        return (int) $id;
    }
}
