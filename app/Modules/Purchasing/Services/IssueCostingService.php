<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Services;

use App\Modules\Accounting\DTO\JournalEntryDetailDto;
use App\Modules\Accounting\DTO\JournalEntryDto;
use App\Modules\Accounting\Enums\EntrySource;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\AccountMappingService;
use App\Modules\Accounting\Services\JournalEntryService;
use App\Modules\Purchasing\Models\PurchaseIssue;
use Illuminate\Validation\ValidationException;

/**
 * تحميل تكلفة المواد المنصرفة على مركز تكلفة (مشروع)، أو على حساب المواد الخام لقسم مطبخ.
 * يعمل فقط للإذن الذي حُدد له مركز تكلفة، والإذن بدونه يبقى حركة مخزنية بلا قيد.
 */
class IssueCostingService
{
    public function __construct(
        protected JournalEntryService $journal,
        protected AccountMappingService $mappings
    ) {}

    /**
     * البند الذي لم تُدخل تكلفته يأخذ تكلفة الصنف المسجلة، قبل تسجيل حركته المخزنية
     */
    public function fillMissingCosts(PurchaseIssue $issue): void
    {
        if ($issue->cost_center_id === null) {
            return;
        }

        $issue->loadMissing(['items.product', 'items.productUnit']);

        foreach ($issue->items as $item) {
            if ((float) $item->unit_cost > 0) {
                continue;
            }

            $factor = (float) ($item->productUnit?->conversion_factor ?? 1);
            $unitCost = round((float) $item->product?->cost_price * ($factor > 0 ? $factor : 1.0), 4);
            $item->update(['unit_cost' => $unitCost, 'total_cost' => round((float) $item->quantity * $unitCost, 4)]);
        }

        $issue->update(['total_cost' => round((float) $issue->items->sum('total_cost'), 4)]);
    }

    /**
     * مطابقة القيد بحركات المخزون الفعلية للإذن: ينشئه أو يحدّثه أو يعكسه إذا أُزيل مركز التكلفة
     */
    public function syncEntry(PurchaseIssue $issue): void
    {
        $entry = $issue->journal_entry_id ? JournalEntry::query()->find($issue->journal_entry_id) : null;
        $amount = $issue->cost_center_id !== null ? $this->issuedCost($issue) : 0.0;

        if ($amount <= 0) {
            $this->reverseEntry($issue);

            return;
        }

        $date = $issue->issue_date->toDateString();
        $this->assertDateIsOpen($date);
        if ($entry !== null) {
            $this->assertDateIsOpen($this->dateOf($entry));
        }

        $issue->load(['warehouse', 'kitchenSection']);
        $description = "مواد مصروفة بإذن الصرف رقم: {$issue->issue_number}";
        $dto = new JournalEntryDto(
            date: $date,
            details: [
                new JournalEntryDetailDto(
                    account_id: $issue->kitchenSection->expense_account_id ?? $this->mappings->getAccountId('inventory_issue_expense'),
                    debit: $amount,
                    credit: 0.0,
                    cost_center_id: $issue->cost_center_id,
                    description: $description
                ),
                new JournalEntryDetailDto(
                    account_id: (int) ($issue->warehouse?->account_id ?? $this->mappings->getAccountId('inventory_asset')),
                    debit: 0.0,
                    credit: $amount,
                    description: $description
                ),
            ],
            description: $description,
            source: EntrySource::Inventory->value,
            reference_type: PurchaseIssue::class,
            reference_id: $issue->id
        );

        if ($entry !== null) {
            $this->journal->updatePostedSystemEntry($entry, $dto);

            return;
        }

        $issue->update(['journal_entry_id' => $this->journal->postEntry($this->journal->createEntry($dto))->id]);
    }

    /**
     * عكس قيد الإذن بتاريخه نفسه عند إلغائه
     */
    public function reverseEntry(PurchaseIssue $issue): void
    {
        $entry = $issue->journal_entry_id ? JournalEntry::query()->with('details')->find($issue->journal_entry_id) : null;

        if ($entry === null) {
            return;
        }

        $date = $this->dateOf($entry);
        $this->assertDateIsOpen($date);
        $description = "إلغاء تكلفة إذن الصرف رقم: {$issue->issue_number}";

        $this->journal->postEntry($this->journal->createEntry(new JournalEntryDto(
            date: $date,
            details: $entry->details->map(fn ($line): JournalEntryDetailDto => new JournalEntryDetailDto(
                account_id: (int) $line->account_id,
                debit: (float) $line->credit,
                credit: (float) $line->debit,
                cost_center_id: $line->cost_center_id ? (int) $line->cost_center_id : null,
                description: $description
            ))->all(),
            description: $description,
            source: EntrySource::Inventory->value,
            reference_type: PurchaseIssue::class,
            reference_id: $issue->id
        )));

        $issue->update(['journal_entry_id' => null]);
    }

    protected function issuedCost(PurchaseIssue $issue): float
    {
        $movements = $issue->stockMovements()->with('product')->get();

        $withoutCost = $movements->first(fn ($movement): bool => (float) $movement->quantity > 0 && (float) $movement->unit_cost <= 0);
        if ($withoutCost !== null) {
            throw ValidationException::withMessages([
                'items' => ["لا توجد تكلفة مسجلة للصنف ({$withoutCost->product?->name}). أدخل تكلفته حتى تُحمَّل على مركز التكلفة."],
            ]);
        }

        return round((float) $movements->sum(fn ($movement): float => (float) $movement->total_cost), 2);
    }

    protected function assertDateIsOpen(string $date): void
    {
        if (! FiscalYear::checkDate($date)) {
            throw ValidationException::withMessages(['issue_date' => ["التاريخ {$date} لا يقع ضمن سنة مالية مفتوحة."]]);
        }
    }

    protected function dateOf(JournalEntry $entry): string
    {
        return substr((string) $entry->getRawOriginal('date'), 0, 10);
    }
}
