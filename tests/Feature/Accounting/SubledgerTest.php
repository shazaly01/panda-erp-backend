<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\DTO\JournalEntryDetailDto;
use App\Modules\Accounting\DTO\JournalEntryDto;
use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\JournalEntryService;
use App\Modules\Accounting\Services\Subledger\SubledgerService;
use App\Modules\Core\Enums\PartnerStatus;
use App\Modules\Core\Models\Partner;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\ApiTestCase;

class SubledgerTest extends ApiTestCase
{
    protected Currency $currency;
    protected Account $receivable;
    protected Account $cash;
    protected Account $revenue;
    protected Partner $customer;
    protected JournalEntryService $journal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();
        $this->journal = app(JournalEntryService::class);

        $this->currency = Currency::create([
            'name' => 'جنيه سوداني', 'code' => 'SDG', 'symbol' => 'SDG', 'exchange_rate' => 1.0, 'is_base' => true,
        ]);

        FiscalYear::create([
            'name'       => 'السنة المالية',
            'start_date' => now()->startOfYear()->format('Y-m-d'),
            'end_date'   => now()->endOfYear()->format('Y-m-d'),
            'status'     => FiscalYearStatus::Open,
        ]);

        $this->receivable = $this->leaf('11201', 'العملاء', AccountType::ASSET, AccountNature::Debit, SubledgerType::Receivable);
        $this->cash = $this->leaf('11101', 'الخزينة', AccountType::ASSET, AccountNature::Debit);
        $this->revenue = $this->leaf('4101', 'المبيعات', AccountType::REVENUE, AccountNature::Credit);

        AccountMapping::updateOrCreate(
            ['key' => 'sales_receivables', 'branch_id' => null],
            ['name' => 'العملاء', 'account_id' => $this->receivable->id]
        );

        $this->customer = $this->partner('C-001', 'أحمد محمد', '0912345678');
    }

    public function test_line_on_control_account_without_party_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->postEntry(1000, null);
    }

    public function test_line_with_wrong_party_type_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->postEntry(1000, ['App\\Modules\\HR\\Models\\Employee', '1']);
    }

    public function test_short_party_key_is_normalized_to_full_class_name(): void
    {
        $this->postEntry(500, ['partner', (string) $this->customer->id]);

        $this->assertDatabaseHas('journal_entry_details', [
            'account_id' => $this->receivable->id,
            'party_type' => Partner::class,
            'party_id'   => $this->customer->id,
        ]);

        // علاقة الشريك بقيوده تعمل بعد توحيد الصيغة (كانت تبحث بالاسم المختصر فلا تجد شيئاً)
        $this->assertTrue($this->customer->journalDetails()->exists());
    }

    public function test_customer_balance_and_party_statement_are_exact(): void
    {
        $this->postEntry(1500, [Partner::class, (string) $this->customer->id]);          // فاتورة: مدين 1500
        $this->postEntry(-400, [Partner::class, (string) $this->customer->id]);          // قبض: دائن 400

        $other = $this->partner('C-002', 'عميل آخر', '0999999999');
        $this->postEntry(200, [Partner::class, (string) $other->id]);

        $this->assertSame(1100.0, app(SubledgerService::class)->balance(SubledgerType::Receivable, $this->customer->id));

        $response = $this->getJson('/api/accounting/reports/account-statement?' . http_build_query([
            'from_date'   => now()->startOfYear()->format('Y-m-d'),
            'to_date'     => now()->endOfYear()->format('Y-m-d'),
            'target_type' => 'customer',
            'target_id'   => $this->customer->id,
        ]));

        $response->assertOk()
            ->assertJsonPath('data.party_info.name', 'أحمد محمد')
            ->assertJsonPath('data.summary.closing_balance', 1100)
            ->assertJsonCount(2, 'data.transactions');
    }

    public function test_subledger_trial_balance_reconciles_with_control_account_including_unassigned(): void
    {
        $this->postEntry(1000, [Partner::class, (string) $this->customer->id]);

        // سطر قديم بلا طرف (سابق لتفعيل الدفتر المساعد) يُدرج مباشرة متجاوزاً الحارس
        $legacyEntry = JournalEntry::create([
            'date' => now()->format('Y-m-d'), 'description' => 'قيد قديم', 'currency_id' => $this->currency->id,
            'status' => 'posted', 'source' => 'manual', 'entry_number' => 'LEGACY-1',
        ]);
        DB::table('journal_entry_details')->insert([
            ['journal_entry_id' => $legacyEntry->id, 'account_id' => $this->receivable->id, 'debit' => 300, 'credit' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['journal_entry_id' => $legacyEntry->id, 'account_id' => $this->revenue->id, 'debit' => 0, 'credit' => 300, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $trial = app(SubledgerService::class)->trialBalance(SubledgerType::Receivable);

        $this->assertSame(1000.0, $trial['parties'][0]['balance']);
        $this->assertSame(300.0, $trial['unassigned_balance']);
        $this->assertSame(1300.0, $trial['total_balance']);
        $this->assertSame(1300.0, $this->receivable->fresh()->getCurrentBalance());

        $statement = $this->getJson('/api/accounting/reports/account-statement?' . http_build_query([
            'from_date'   => now()->startOfYear()->format('Y-m-d'),
            'to_date'     => now()->endOfYear()->format('Y-m-d'),
            'target_type' => 'account',
            'target_id'   => $this->receivable->id,
        ]));

        $statement->assertOk()
            ->assertJsonPath('data.subledger.assigned_balance', 1000)
            ->assertJsonPath('data.subledger.unassigned_balance', 300);
    }

    public function test_search_returns_customer_with_balance_and_hides_control_account_in_receipt(): void
    {
        $this->postEntry(750, [Partner::class, (string) $this->customer->id]);

        $blocked = $this->partner('C-009', 'أحمد الموقوف', '0911111111', PartnerStatus::BLOCKED);

        $results = $this->getJson('/api/accounting/parties/search?q=' . urlencode('أحمد') . '&context=receipt')
            ->assertOk()
            ->json('data');

        $customerRow = collect($results)->firstWhere('key', "partner_cust_{$this->customer->id}");
        $this->assertNotNull($customerRow);
        $this->assertSame($this->receivable->id, $customerRow['account_id']);
        $this->assertEquals(750, $customerRow['balance']);
        $this->assertSame('customer', $customerRow['statement_type']);

        // الموقوف يظهر (لتحصيل دينه) مع وسم حالته
        $blockedRow = collect($results)->firstWhere('key', "partner_cust_{$blocked->id}");
        $this->assertSame('موقوف', $blockedRow['status_label']);

        // الحساب الرئيسي لا يُعرض للاختيار المباشر في السندات، ويُعرض في كشوف الحساب
        $byCode = fn (string $context) => collect(
            $this->getJson("/api/accounting/parties/search?q=11201&context={$context}")->json('data')
        )->firstWhere('key', "acc_{$this->receivable->id}");

        $this->assertNull($byCode('receipt'));
        $this->assertNotNull($byCode('statement'));
    }

    protected function postEntry(float $amount, ?array $party): void
    {
        $isDebit = $amount >= 0;
        $value = abs($amount);

        $entry = $this->journal->createEntry(new JournalEntryDto(
            date: now()->format('Y-m-d'),
            details: [
                new JournalEntryDetailDto(
                    account_id: $this->receivable->id,
                    debit: $isDebit ? $value : 0.0,
                    credit: $isDebit ? 0.0 : $value,
                    party_type: $party[0] ?? null,
                    party_id: $party[1] ?? null,
                ),
                new JournalEntryDetailDto(
                    account_id: $isDebit ? $this->revenue->id : $this->cash->id,
                    debit: $isDebit ? 0.0 : $value,
                    credit: $isDebit ? $value : 0.0,
                ),
            ],
            description: 'اختبار الدفتر المساعد',
            currency_id: $this->currency->id,
        ));

        $this->journal->postEntry($entry);
    }

    protected function leaf(string $code, string $name, AccountType $type, AccountNature $nature, ?SubledgerType $role = null): Account
    {
        return Account::create([
            'code' => $code, 'name' => $name, 'type' => $type, 'nature' => $nature,
            'currency_id' => $this->currency->id, 'level' => 3, 'is_transactional' => true, 'is_active' => true,
            'subledger_type' => $role,
        ]);
    }

    protected function partner(string $code, string $name, string $phone, PartnerStatus $status = PartnerStatus::ACTIVE): Partner
    {
        return Partner::create([
            'partner_code' => $code, 'name' => $name, 'phone' => $phone,
            'is_customer' => true, 'is_supplier' => false, 'status' => $status,
        ]);
    }
}
