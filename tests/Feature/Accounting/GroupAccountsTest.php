<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\TreasuryService;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\ApiTestCase;

/**
 * الحساب المجلّد (رئيسي يضم حسابات فرعية) لا تُسجَّل عليه مبالغ مباشرة، حتى لا تختفي عن أرصدة أبنائه:
 * مجلّد الخزائن يُربط في التوجيه كحساب رئيسي، والقيود اليدوية ترفضه، وإضافة ابن تحت حساب حركي تحوّله لمجلّد.
 */
class GroupAccountsTest extends ApiTestCase
{
    protected Currency $currency;

    protected Account $cashFolder;   // النقدية بالصناديق (مجلّد)

    protected Account $mainBox;      // الخزنة الرئيسية

    protected Account $capital;

    protected function setUp(): void
    {
        parent::setUp();

        $this->currency = Currency::create([
            'name' => 'جنيه سوداني', 'code' => 'SDG', 'symbol' => 'SDG', 'exchange_rate' => 1.0, 'is_base' => true,
        ]);

        FiscalYear::create([
            'name'       => 'السنة المالية الحالية',
            'start_date' => now()->startOfYear()->format('Y-m-d'),
            'end_date'   => now()->endOfYear()->format('Y-m-d'),
            'status'     => FiscalYearStatus::Open,
        ]);

        $this->cashFolder = $this->account('11101', 'النقدية بالصناديق', AccountType::ASSET, AccountNature::Debit, false);
        $this->mainBox = $this->account('11101001', 'الخزنة الرئيسية', AccountType::ASSET, AccountNature::Debit, true, $this->cashFolder);
        $this->capital = $this->account('3101', 'رأس المال', AccountType::EQUITY, AccountNature::Credit, true);

        Permission::firstOrCreate(['name' => 'account_mapping.manage', 'guard_name' => 'api']);
        $this->accountantUser->givePermissionTo('account_mapping.manage');

        $this->actingAsAccountant();
    }

    public function test_manual_entry_rejects_group_account_and_accepts_its_child(): void
    {
        $this->postJson('/api/accounting/journal-entries', $this->entryPayload($this->cashFolder))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('details.0.account_id');

        $this->postJson('/api/accounting/journal-entries', $this->entryPayload($this->mainBox))
            ->assertCreated();
    }

    public function test_manual_entry_rejects_transactional_account_that_has_children(): void
    {
        // حساب قديم مُعلَّم بالخطأ كحركي رغم أنه يضم أبناء
        $this->cashFolder->update(['is_transactional' => true]);

        $this->postJson('/api/accounting/journal-entries', $this->entryPayload($this->cashFolder))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('details.0.account_id');
    }

    public function test_box_parent_mapping_accepts_only_group_accounts(): void
    {
        $mapping = AccountMapping::create([
            'key' => 'treasury_box_parent', 'name' => 'النقدية بالصناديق', 'account_id' => $this->cashFolder->id, 'is_system' => true,
        ]);

        $this->putJson("/api/accounting/account-mappings/{$mapping->id}", ['account_id' => $this->mainBox->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('account_id');

        $this->putJson("/api/accounting/account-mappings/{$mapping->id}", ['account_id' => $this->cashFolder->id])
            ->assertOk()
            ->assertJsonPath('data.expects_group_account', true);

        // باقي المفاتيح تبقى على حساب حركي
        $regular = AccountMapping::create([
            'key' => 'equity_retained_earnings', 'name' => 'الأرباح المبقاة', 'account_id' => $this->capital->id, 'is_system' => true,
        ]);

        $this->putJson("/api/accounting/account-mappings/{$regular->id}", ['account_id' => $this->cashFolder->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('account_id');
    }

    public function test_new_box_account_is_created_inside_group_folder(): void
    {
        AccountMapping::create([
            'key' => 'treasury_box_parent', 'name' => 'النقدية بالصناديق', 'account_id' => $this->cashFolder->id, 'is_system' => true,
        ]);

        $box = app(TreasuryService::class)->createBox([
            'name' => 'خزنة الفرع', 'currency_id' => $this->currency->id,
        ]);

        $boxAccount = Account::find($box->account_id);
        $this->assertSame($this->cashFolder->id, $boxAccount->parent_id);
        $this->assertTrue($boxAccount->is_transactional);
        $this->assertFalse($this->cashFolder->fresh()->is_transactional);
    }

    public function test_adding_child_converts_empty_transactional_parent_to_group(): void
    {
        $this->postJson('/api/accounting/accounts', $this->childPayload('3101001', $this->capital))->assertCreated();

        $this->assertFalse($this->capital->fresh()->is_transactional);
    }

    public function test_adding_child_under_transactional_parent_with_entries_is_rejected(): void
    {
        $this->postedEntry($this->mainBox, $this->capital, 100);

        $this->postJson('/api/accounting/accounts', $this->childPayload('11101001001', $this->mainBox))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('parent_id');

        $this->assertTrue($this->mainBox->fresh()->is_transactional);
    }

    public function test_group_account_with_children_cannot_become_transactional(): void
    {
        $this->putJson("/api/accounting/accounts/{$this->cashFolder->id}", [
            'code'             => $this->cashFolder->code,
            'name'             => $this->cashFolder->name,
            'type'             => AccountType::ASSET->value,
            'nature'           => AccountNature::Debit->value,
            'is_transactional' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('is_transactional');

        $this->assertFalse($this->cashFolder->fresh()->is_transactional);
    }

    protected function account(
        string $code,
        string $name,
        AccountType $type,
        AccountNature $nature,
        bool $transactional,
        ?Account $parent = null
    ): Account {
        return Account::create([
            'code' => $code, 'name' => $name, 'type' => $type, 'nature' => $nature,
            'currency_id' => $this->currency->id, 'is_transactional' => $transactional, 'is_active' => true,
            'parent_id' => $parent?->id,
        ]);
    }

    protected function entryPayload(Account $debitAccount): array
    {
        return [
            'date'        => now()->format('Y-m-d'),
            'description' => 'إيداع رأس المال',
            'currency_id' => $this->currency->id,
            'details'     => [
                ['account_id' => $debitAccount->id, 'debit' => 500, 'credit' => 0],
                ['account_id' => $this->capital->id, 'debit' => 0, 'credit' => 500],
            ],
        ];
    }

    protected function childPayload(string $code, Account $parent): array
    {
        return [
            'code'             => $code,
            'name'             => 'حساب فرعي',
            'type'             => $parent->type->value,
            'nature'           => $parent->nature->value,
            'parent_id'        => $parent->id,
            'currency_id'      => $this->currency->id,
            'is_transactional' => true,
        ];
    }

    protected function postedEntry(Account $debit, Account $credit, float $amount): void
    {
        $entry = JournalEntry::create([
            'date' => now()->format('Y-m-d'), 'description' => 'قيد اختبار', 'currency_id' => $this->currency->id,
            'status' => 'posted', 'source' => 'manual', 'entry_number' => 'GA-' . uniqid(),
        ]);

        foreach ([[$debit, $amount, 0], [$credit, 0, $amount]] as [$account, $dr, $cr]) {
            DB::table('journal_entry_details')->insert([
                'journal_entry_id' => $entry->id, 'account_id' => $account->id,
                'debit' => $dr, 'credit' => $cr, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
