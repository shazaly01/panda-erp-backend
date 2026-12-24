<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\DTO\JournalEntryDetailDto;
use App\Modules\Accounting\DTO\JournalEntryDto;
use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\EntryStatus;
use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Services\JournalEntryService;
use Illuminate\Validation\ValidationException;
use Tests\ApiTestCase;

/**
 * علامة "يتطلب مركز تكلفة" تُفرض عند الترحيل وتُورث من الحساب الأب لكل حساباته التفصيلية،
 * والمسودات لا تُفحص لأنها قد تكون غير مكتملة.
 */
class CostCenterRequirementTest extends ApiTestCase
{
    protected Currency $currency;
    protected Account $cash;
    protected Account $salaries;
    protected JournalEntryService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();
        $this->service = app(JournalEntryService::class);

        $this->currency = Currency::create([
            'name' => 'جنيه سوداني', 'code' => 'SDG', 'symbol' => 'SDG', 'exchange_rate' => 1.0, 'is_base' => true,
        ]);

        FiscalYear::create([
            'name'       => 'السنة المالية الحالية',
            'start_date' => now()->startOfYear()->format('Y-m-d'),
            'end_date'   => now()->endOfYear()->format('Y-m-d'),
            'status'     => FiscalYearStatus::Open,
        ]);

        $this->cash = $this->account('1101', 'الخزنة', AccountType::ASSET, AccountNature::Debit, true);
        // العلامة على الأب فقط: الحساب التفصيلي يرثها
        $expenses = $this->account('6', 'المصروفات التشغيلية', AccountType::EXPENSE, AccountNature::Debit, false, null, true);
        $this->salaries = $this->account('6101', 'الرواتب', AccountType::EXPENSE, AccountNature::Debit, true, $expenses);
    }

    public function test_posting_rejects_a_line_without_cost_center_on_an_account_inheriting_the_requirement(): void
    {
        // المسودة تُحفظ بلا مركز
        $entry = $this->service->createEntry($this->dto(null));
        $this->assertSame(EntryStatus::Draft, $entry->status);

        try {
            $this->service->postEntry($entry);
            $this->fail('كان يجب رفض الترحيل لغياب مركز التكلفة.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('6101 - الرواتب', $e->errors()['cost_center_id'][0]);
        }

        $this->assertSame(EntryStatus::Draft, $entry->fresh()->status);
    }

    public function test_posting_succeeds_when_the_required_cost_center_is_present(): void
    {
        $center = CostCenter::create(['code' => 'KRT', 'name' => 'فرع الخرطوم', 'is_active' => true]);

        $entry = $this->service->postEntry($this->service->createEntry($this->dto($center->id)));

        $this->assertSame(EntryStatus::Posted, $entry->fresh()->status);
    }

    protected function dto(?int $costCenterId): JournalEntryDto
    {
        return new JournalEntryDto(
            date: now()->format('Y-m-d'),
            details: [
                new JournalEntryDetailDto(account_id: $this->salaries->id, debit: 100, credit: 0, cost_center_id: $costCenterId),
                new JournalEntryDetailDto(account_id: $this->cash->id, debit: 0, credit: 100),
            ],
            description: 'قيد اختبار مركز التكلفة الإلزامي',
            currency_id: $this->currency->id,
            source: 'manual'
        );
    }

    protected function account(
        string $code,
        string $name,
        AccountType $type,
        AccountNature $nature,
        bool $transactional,
        ?Account $parent = null,
        bool $requiresCostCenter = false
    ): Account {
        return Account::create([
            'code' => $code, 'name' => $name, 'type' => $type, 'nature' => $nature,
            'currency_id' => $this->currency->id, 'is_transactional' => $transactional, 'is_active' => true,
            'parent_id' => $parent?->id, 'requires_cost_center' => $requiresCostCenter,
        ]);
    }
}
