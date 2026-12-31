<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services;

use App\Modules\Accounting\DTO\JournalEntryDetailDto;
use App\Modules\Accounting\DTO\JournalEntryDto;
use App\Modules\Accounting\Enums\EntrySource;
use App\Modules\Accounting\Enums\EntryStatus;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalEntryDetail;
use App\Modules\Accounting\Services\AccountMappingService;
use App\Modules\Accounting\Services\CostCenterRequirementService;
use App\Modules\Accounting\Services\JournalEntryService;
use App\Modules\Loyalty\Models\LoyaltySettings;
use App\Modules\Loyalty\Models\PointMovement;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * التزام المنشأة بنقاط الأعضاء. قيد واحد في اليوم يجعل رصيد الحساب مساوياً لقيمة النقاط القائمة،
 * فيشمل الكسب والانتهاء والتسويات وتغيير قيمة النقطة دون قيد لكل فاتورة
 */
class LiabilityService
{
    public function __construct(
        protected AccountMappingService $mappings,
        protected JournalEntryService $journal,
        protected CostCenterRequirementService $costCenters
    ) {}

    public function liabilityAccountId(): int
    {
        return $this->mappings->getAccountId(LoyaltyInstaller::LIABILITY_KEY);
    }

    public function expenseAccountId(): int
    {
        return $this->mappings->getAccountId(LoyaltyInstaller::EXPENSE_KEY);
    }

    public function needsCostCenter(): bool
    {
        try {
            return $this->costCenters->requiresCostCenter($this->expenseAccountId());
        } catch (Throwable) {
            // الحساب لم يُنشأ بعد (قبل loyalty:install)، فلا قيد يتطلب مركزاً
            return false;
        }
    }

    /**
     * قيمة نقاط الأعضاء. الرصيد السالب دين لا يُسترد نقداً، فلا يُنقص التزامنا للآخرين
     */
    public function outstandingPoints(?CarbonInterface $until = null): float
    {
        $balances = PointMovement::query()
            ->when($until, fn ($q) => $q->where('created_at', '<=', $until))
            ->groupBy('member_id')
            ->selectRaw('SUM(points) as balance');

        return round((float) DB::query()->fromSub($balances, 'balances')->where('balance', '>', 0)->sum('balance'), 4);
    }

    public function ledgerBalance(CarbonInterface $until): float
    {
        $totals = JournalEntryDetail::query()
            ->where('account_id', $this->liabilityAccountId())
            ->whereHas('entry', fn ($q) => $q->where('status', EntryStatus::Posted)->whereDate('date', '<=', $until->toDateString()))
            ->selectRaw('COALESCE(SUM(credit), 0) - COALESCE(SUM(debit), 0) as balance')
            ->value('balance');

        return round((float) $totals, 2);
    }

    /**
     * قيد يوم مضى، بتاريخه هو لا بتاريخ التشغيل، فلا ينتقل مصروف آخر السنة إلى التي بعدها
     */
    public function closeDay(CarbonInterface $day): ?JournalEntry
    {
        $end = $day->copy()->endOfDay();
        $settings = LoyaltySettings::current();
        $target = round($this->outstandingPoints($end) * (float) $settings->point_value, 2);
        $difference = round($target - $this->ledgerBalance($end), 2);

        if (abs($difference) < 0.01) {
            return null;
        }

        $amount = abs($difference);
        $increases = $difference > 0;
        $description = "التزام نقاط الولاء في {$day->toDateString()}";

        return DB::transaction(function () use ($day, $settings, $amount, $increases, $description): JournalEntry {
            $entry = $this->journal->createEntry(new JournalEntryDto(
                date: $day->toDateString(),
                details: [
                    new JournalEntryDetailDto(
                        account_id: $this->expenseAccountId(),
                        debit: $increases ? $amount : 0.0,
                        credit: $increases ? 0.0 : $amount,
                        cost_center_id: $settings->cost_center_id,
                        description: $description
                    ),
                    new JournalEntryDetailDto(
                        account_id: $this->liabilityAccountId(),
                        debit: $increases ? 0.0 : $amount,
                        credit: $increases ? $amount : 0.0,
                        description: $description
                    ),
                ],
                description: $description,
                currency_id: (int) Currency::base()->value('id') ?: null,
                source: EntrySource::Loyalty->value
            ));

            return $this->journal->postEntry($entry);
        });
    }
}
