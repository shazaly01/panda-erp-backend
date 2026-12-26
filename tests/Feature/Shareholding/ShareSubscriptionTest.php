<?php

declare(strict_types=1);

namespace Tests\Feature\Shareholding;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\VoucherService;
use App\Modules\Shareholding\Enums\MemberStatus;
use App\Modules\Shareholding\Enums\SubscriptionStatus;
use App\Modules\Shareholding\Models\Member;
use App\Modules\Shareholding\Models\ShareCertificate;
use App\Modules\Shareholding\Models\ShareSubscription;

class ShareSubscriptionTest extends ShareholdingTestCase
{
    public function test_module_is_closed_until_enabled(): void
    {
        config(['shareholding.enabled' => false]);

        $this->getJson('/api/shareholding/members')->assertNotFound()->assertJsonPath('code', 'shareholding_disabled');
    }

    public function test_user_without_permission_is_refused(): void
    {
        $this->actingAsAccountant();

        $this->getJson('/api/shareholding/members')->assertForbidden();
        $this->getJson('/api/shareholding/summary')->assertForbidden();
    }

    public function test_install_command_is_repeatable_and_changes_nothing_the_second_time(): void
    {
        $accounts = Account::count();

        $this->artisan('shareholding:install')->assertSuccessful();

        $this->assertSame($accounts, Account::count());
        $this->assertSame($this->mapped('legal_reserve')->id, $this->mapped('entry_fees')->id);
    }

    public function test_installments_complete_shares_one_by_one_and_fee_goes_to_legal_reserve(): void
    {
        $this->terms();
        $khaled = $this->member('خالد');
        $id = $this->buy($khaled, 2, '2025-01-10', 10000);

        // 5,000 رسوم + 5,000 من قيمة السهم: لا سهم مكتمل بعد
        $this->assertSame(0, $khaled->sharesBalance());
        $this->assertSame(MemberStatus::Pending, $khaled->refresh()->status);
        $this->assertSame(5000.0, $this->credit('legal_reserve'));
        $this->assertSame(5000.0, $this->credit('member_capital'));

        $this->pay($id, 6500, '2025-02-15')->assertOk()->assertJsonPath('data.shares_completed', 1);
        $this->assertSame(1, $khaled->sharesBalance());
        $this->assertSame(MemberStatus::Active, $khaled->refresh()->status);
        $this->assertSame('2025-03-01', $khaled->movements()->first()->counts_from->toDateString());

        $this->pay($id, 20000, '2025-03-01')->assertUnprocessable();
        $this->pay($id, 11500, '2025-03-01')->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.remaining', 0);

        $this->assertSame(2, $khaled->sharesBalance());
        $this->assertSame([[1, 1], [2, 2]], ShareCertificate::orderBy('id')->get()->map(fn ($c) => [$c->serial_from, $c->serial_to])->all());
        $this->assertBooksAreRight();
    }

    public function test_price_change_does_not_touch_earlier_purchase_and_existing_member_pays_no_second_fee(): void
    {
        $this->terms();
        $ahmed = $this->member('أحمد');
        $this->buy($ahmed, 1, '2025-01-01');

        $this->postJson('/api/shareholding/share-terms', [
            'effective_from' => '2025-06-01', 'share_value' => 15000, 'entry_fee' => 7000, 'decision_ref' => 'ق-9',
        ])->assertCreated();

        $second = ShareSubscription::findOrFail($this->buy($ahmed, 1, '2025-06-01'));

        $this->assertSame(15000.0, (float) $second->share_value);
        $this->assertSame(0.0, (float) $second->entry_fee);
        $this->assertSame(26500.0, $this->credit('member_capital'));
        $this->assertBooksAreRight();
    }

    public function test_unposting_or_deleting_the_receipt_takes_the_shares_back(): void
    {
        $this->terms();
        $ahmed = $this->member('أحمد');
        $id = $this->buy($ahmed, 3, '2025-01-01');
        $voucher = Voucher::latest('id')->first();

        app(VoucherService::class)->unpostVoucher($voucher);

        $this->assertSame(0, $ahmed->sharesBalance());
        $this->assertSame(MemberStatus::Pending, $ahmed->refresh()->status);
        $this->assertSame(SubscriptionStatus::Open, ShareSubscription::find($id)->status);
        $this->assertSame(0, ShareCertificate::active()->count());
        $this->assertBooksAreRight();

        app(VoucherService::class)->postVoucher($voucher->refresh());

        $this->assertSame(3, $ahmed->sharesBalance());
        $this->assertBooksAreRight();
    }

    public function test_receipt_of_transferred_shares_cannot_be_unposted(): void
    {
        $this->terms();
        $ahmed = $this->member('أحمد');
        $sara = $this->member('سارة');
        $this->buy($ahmed, 3, '2025-01-01');
        $voucher = Voucher::latest('id')->first();
        $this->buy($sara, 1, '2025-01-01');

        $requestId = $this->postJson('/api/shareholding/requests', [
            'type' => 'transfer', 'member_id' => $ahmed->id, 'to_member_id' => $sara->id, 'shares_count' => 1, 'request_date' => '2025-02-01',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/shareholding/requests/{$requestId}/approve", ['decision_ref' => 'م-1', 'decision_date' => '2025-02-01'])->assertOk();

        $this->assertThrows(fn () => app(VoucherService::class)->unpostVoucher($voucher->refresh()));
        $this->assertSame(2, $ahmed->sharesBalance());
        $this->assertBooksAreRight();
    }

    public function test_ownership_limit_applies_to_everyone_but_founders(): void
    {
        $this->terms(limit: 10);
        $founder = $this->member('مؤسس', isFounder: true);
        $this->buy($founder, 90, '2025-01-01');

        $ahmed = $this->member('أحمد');
        $this->buy($ahmed, 10, '2025-01-02');

        $this->postJson('/api/shareholding/subscriptions', ['member_id' => $ahmed->id, 'date' => '2025-01-03', 'shares_count' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('shares_count');
    }

    public function test_opening_import_moves_existing_capital_to_member_names_without_doubling_it(): void
    {
        $oldCapital = $this->account('3101', 'رأس المال', AccountType::EQUITY, AccountNature::Credit, true, '3');
        $this->entry('2025-01-01', $this->cash, $oldCapital, 28500);

        $this->postJson('/api/shareholding/subscriptions/import-opening', [
            'as_of' => '2025-01-01', 'offset_account_id' => $oldCapital->id,
            'members' => [
                ['name' => 'أحمد', 'date' => '2020-03-01', 'shares_count' => 2, 'share_value' => 10000],
                ['name' => 'سارة', 'date' => '2024-05-10', 'shares_count' => 1, 'share_value' => 11500, 'paid_amount' => 8500],
            ],
        ])->assertCreated()->assertJsonPath('data.total_paid', 28500);

        $this->assertSame(0.0, round($oldCapital->getCurrentBalance(), 2));
        $this->assertSame(28500.0, $this->credit('member_capital'));

        $ahmed = Member::firstWhere('name', 'أحمد');
        $sara = Member::firstWhere('name', 'سارة');
        $this->assertSame(2, $ahmed->sharesBalance());
        $this->assertSame('2020-03-01', $ahmed->joined_at->toDateString());
        $this->assertSame(0, $sara->sharesBalance());

        // سارة تكمل ما بقي عليها بعد استخدام النظام
        $this->pay($sara->subscriptions()->value('id'), 3000, '2025-04-01')->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertSame(1, $sara->sharesBalance());
        $this->assertBooksAreRight();
    }

    public function test_quote_matches_what_is_saved_and_writes_nothing(): void
    {
        $this->terms();
        $ahmed = $this->member('أحمد');
        $quote = fn (array $params) => $this->getJson('/api/shareholding/subscriptions/quote?' . http_build_query($params));

        $new = ['member_id' => $ahmed->id, 'date' => '2025-01-01', 'shares_count' => 10];
        $quote($new)->assertOk()->assertJsonPath('data.due', 120000)->assertJsonPath('data.remaining_after', 0)->assertJsonPath('data.completes_shares', 10);
        $quote([...$new, 'amount' => 60000])->assertOk()
            ->assertJsonPath('data.fee_part', 5000)
            ->assertJsonPath('data.completed_after', 4)
            ->assertJsonPath('data.partial_after', 9000)
            ->assertJsonPath('data.remaining_after', 60000);
        $quote([...$new, 'amount' => 120001])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->assertDatabaseCount('shr_subscriptions', 0);

        $id = $this->buy($ahmed, 10, '2025-01-01', 60000);
        $this->assertSame(4, $ahmed->sharesBalance());

        // دفعة ثانية: لا رسوم مرة أخرى، وتُكمل السهم الخامس
        $quote(['subscription_id' => $id, 'amount' => 2500])->assertOk()
            ->assertJsonPath('data.due', 60000)
            ->assertJsonPath('data.fee_part', 0)
            ->assertJsonPath('data.completes_shares', 1)
            ->assertJsonPath('data.partial_after', 0);
        $this->pay($id, 2500, '2025-02-01')->assertOk();
        $this->assertSame(5, $ahmed->sharesBalance());

        $quote([...$new, 'shares_count' => 1])->assertOk()->assertJsonPath('data.due', 11500);
        $quote([...$new, 'date' => '2020-01-01'])->assertUnprocessable()->assertJsonValidationErrors('date');
    }

    public function test_unpaid_subscription_can_be_cancelled_and_paid_one_cannot(): void
    {
        $this->terms();
        $ahmed = $this->member('أحمد');
        $unpaid = $this->buy($ahmed, 1, '2025-01-01', 0);
        $this->postJson("/api/shareholding/subscriptions/{$unpaid}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

        $paid = $this->buy($ahmed, 1, '2025-01-01', 6000);
        $this->postJson("/api/shareholding/subscriptions/{$paid}/cancel")->assertUnprocessable();
    }

    public function test_member_appears_in_voucher_search_only_when_module_is_enabled(): void
    {
        $this->member('أحمد الطيب');
        $keys = fn (): array => array_column(app()->make(\App\Modules\Accounting\Services\AccountPartySearchService::class)->search('أحمد', [], 10, 'payment'), 'type_key');

        $this->assertContains('member', $keys());

        config(['shareholding.enabled' => false]);
        $this->app->forgetInstance(\App\Modules\Accounting\Services\AccountPartySearchService::class);
        $this->assertNotContains('member', $keys());
    }

    protected function pay(int $subscriptionId, float $amount, string $date)
    {
        return $this->postJson("/api/shareholding/subscriptions/{$subscriptionId}/pay", ['amount' => $amount, 'date' => $date, 'box_id' => $this->box->id]);
    }
}
