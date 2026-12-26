<?php

declare(strict_types=1);

namespace Tests\Feature\Shareholding;

use App\Models\Permission;
use App\Modules\Accounting\DTO\JournalEntryDetailDto;
use App\Modules\Accounting\DTO\JournalEntryDto;
use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Accounting\Models\Box;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\JournalEntryService;
use App\Modules\Accounting\Services\Reporting\BalanceSheetService;
use App\Modules\Shareholding\Models\Member;
use App\Modules\Shareholding\Models\ShareTerms;
use App\Modules\Shareholding\Services\ShareholdingReportService;
use Tests\ApiTestCase;

abstract class ShareholdingTestCase extends ApiTestCase
{
    protected Currency $currency;
    protected FiscalYear $year;
    protected FiscalYear $nextYear;
    protected Account $cash;
    protected Account $revenue;
    protected Account $expense;
    protected Account $retained;
    protected Box $box;

    protected function setUp(): void
    {
        parent::setUp();

        config(['shareholding.enabled' => true]);
        $this->actingAsAdmin();

        $this->currency = Currency::create([
            'name' => 'جنيه سوداني', 'code' => 'SDG', 'symbol' => 'SDG', 'exchange_rate' => 1.0, 'is_base' => true,
        ]);
        $this->year = $this->fiscalYear(2025);
        $this->nextYear = $this->fiscalYear(2026);

        $this->account('1', 'الأصول', AccountType::ASSET, AccountNature::Debit, false);
        $this->account('2', 'الخصوم', AccountType::LIABILITY, AccountNature::Credit, false);
        $this->account('214', 'التزامات أخرى', AccountType::LIABILITY, AccountNature::Credit, false, '2');
        $this->account('3', 'حقوق الملكية', AccountType::EQUITY, AccountNature::Credit, false);
        $this->retained = $this->account('3102', 'الأرباح المبقاة', AccountType::EQUITY, AccountNature::Credit, true, '3');
        $this->cash = $this->account('11101', 'الخزينة', AccountType::ASSET, AccountNature::Debit, true, '1');
        $this->revenue = $this->account('4101', 'الإيرادات', AccountType::REVENUE, AccountNature::Credit);
        $this->expense = $this->account('6101', 'المصروفات', AccountType::EXPENSE, AccountNature::Debit);

        AccountMapping::create(['key' => 'equity_retained_earnings', 'name' => 'الأرباح المبقاة', 'account_id' => $this->retained->id]);
        $this->box = Box::create(['name' => 'الخزينة الرئيسية', 'account_id' => $this->cash->id, 'currency_id' => $this->currency->id, 'is_active' => true]);

        $this->artisan('shareholding:install')->assertSuccessful();
        $this->grantAllToAdmin();
    }

    protected function grantAllToAdmin(): void
    {
        $this->adminUser->roles()->first()->givePermissionTo(Permission::where('guard_name', 'api')->get());
    }

    protected function fiscalYear(int $year): FiscalYear
    {
        return FiscalYear::create([
            'name' => "سنة {$year}", 'start_date' => "{$year}-01-01", 'end_date' => "{$year}-12-31", 'status' => FiscalYearStatus::Open,
        ]);
    }

    protected function account(string $code, string $name, AccountType $type, AccountNature $nature, bool $isTransactional = true, ?string $parentCode = null): Account
    {
        return Account::create([
            'code' => $code, 'name' => $name, 'type' => $type, 'nature' => $nature, 'is_transactional' => $isTransactional, 'is_active' => true,
            'parent_id' => $parentCode ? Account::where('code', $parentCode)->value('id') : null,
            'level' => $parentCode ? 2 : 1,
        ]);
    }

    protected function mapped(string $key): Account
    {
        return Account::findOrFail(AccountMapping::where('key', "shareholding_{$key}")->value('account_id'));
    }

    protected function credit(string $key): float
    {
        return round(-$this->mapped($key)->getCurrentBalance(), 2);
    }

    protected function terms(float $value = 11500, float $fee = 5000, string $from = '2024-01-01', ?float $limit = null): ShareTerms
    {
        return ShareTerms::create([
            'effective_from' => $from, 'share_value' => $value, 'entry_fee' => $fee, 'max_ownership_percent' => $limit, 'decision_ref' => 'ق-1',
        ]);
    }

    protected function member(string $name, bool $isFounder = false): Member
    {
        $id = $this->postJson('/api/shareholding/members', ['name' => $name, 'is_founder' => $isFounder])->assertCreated()->json('data.id');

        return Member::findOrFail($id);
    }

    /**
     * شراء أسهم مع سداد كامل (الرسوم + القيمة) في اليوم نفسه، أو بدفعة محددة
     */
    protected function buy(Member $member, int $shares, string $date, ?float $payment = null): int
    {
        $terms = ShareTerms::effectiveOn($date);
        $payment ??= $shares * (float) $terms->share_value + ($member->refresh()->owesEntryFee() ? (float) $terms->entry_fee : 0);

        return $this->postJson('/api/shareholding/subscriptions', [
            'member_id' => $member->id, 'date' => $date, 'shares_count' => $shares,
            'payment'   => $payment > 0 ? ['amount' => $payment, 'box_id' => $this->box->id] : null,
        ])->assertCreated()->json('data.id');
    }

    protected function entry(string $date, Account $debit, Account $credit, float $amount, ?int $costCenterId = null): JournalEntry
    {
        $service = app(JournalEntryService::class);

        return $service->postEntry($service->createEntry(new JournalEntryDto(
            date: $date,
            details: [
                new JournalEntryDetailDto(account_id: $debit->id, debit: $amount, credit: 0.0, cost_center_id: $costCenterId),
                new JournalEntryDetailDto(account_id: $credit->id, debit: 0.0, credit: $amount, cost_center_id: $costCenterId),
            ],
            description: 'قيد اختبار',
            currency_id: $this->currency->id,
        )));
    }

    protected function profit(string $date, float $amount, ?int $costCenterId = null): JournalEntry
    {
        return $this->entry($date, $this->cash, $this->revenue, $amount, $costCenterId);
    }

    protected function loss(string $date, float $amount, ?int $costCenterId = null): JournalEntry
    {
        return $this->entry($date, $this->expense, $this->cash, $amount, $costCenterId);
    }

    protected function cooperativePolicy(string $from = '2024-01-01'): int
    {
        $template = collect($this->getJson('/api/shareholding/policies/templates')->assertOk()->json('data'))->firstWhere('key', 'cooperative');

        return $this->postJson('/api/shareholding/policies', [
            'name' => $template['name'], 'effective_from' => $from, 'decision_ref' => 'ق-2',
            'members_percent' => $template['members_percent'], 'lines' => $template['lines'],
        ])->assertCreated()->json('data.id');
    }

    /**
     * سجل الأسهم يطابق الحسابات، والميزانية متوازنة
     */
    protected function assertBooksAreRight(string $asOf = '2026-12-31'): void
    {
        $reconciliation = app()->make(ShareholdingReportService::class)->reconciliation();
        $this->assertTrue($reconciliation['is_matched'], json_encode($reconciliation, JSON_UNESCAPED_UNICODE));

        $sheet = app()->make(BalanceSheetService::class)->getBalanceSheet($asOf);
        $this->assertTrue((bool) data_get($sheet, 'summary.is_balanced'), json_encode($sheet['summary'] ?? [], JSON_UNESCAPED_UNICODE));
    }
}
