<?php

declare(strict_types=1);

namespace Tests\Feature\Shareholding;

use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Services\Subledger\SubledgerService;
use App\Modules\Shareholding\Models\SurplusDistribution;

class SurplusDistributionTest extends ShareholdingTestCase
{
    public function test_agreed_example_is_distributed_exactly(): void
    {
        [$ahmed, $sara, $khaled] = $this->agreedExample();

        $response = $this->draft($this->year->id)->assertCreated()
            ->assertJsonPath('data.net_profit', 400000)
            ->assertJsonPath('data.surplus', 400000)
            ->assertJsonPath('data.members_amount', 260000)
            ->assertJsonPath('data.total_share_months', 260);

        $this->assertSame([60000, 40000, 16000, 12000, 8000, 4000], array_column($response->json('data.lines'), 'amount'));
        $this->assertEquals([$ahmed->id => 180000, $sara->id => 80000], array_column($response->json('data.members'), 'amount', 'member_id'));

        $id = $response->json('data.id');
        $this->approve($id)->assertOk()->assertJsonPath('data.status', 'approved');

        $balance = fn ($member): float => app(SubledgerService::class)->balance(SubledgerType::MemberDividend, $member->id);
        $this->assertSame([180000.0, 80000.0, 0.0], [$balance($ahmed), $balance($sara), $balance($khaled)]);
        $this->assertSame(40000.0, $this->credit('board_payable'));
        $this->assertSame(400000.0, round($this->retained->getCurrentBalance(), 2));
        $this->assertBooksAreRight();

        // صرف جزئي لأحمد ثم الباقي للجميع بسند واحد
        $balances = fn () => $this->getJson('/api/shareholding/distributions/dividend-balances')->assertOk();
        $balances()->assertJsonPath('total', 260000)->assertJsonCount(2, 'data');
        $this->pay(['member_ids' => [$ahmed->id], 'amount' => 30000])->assertCreated();
        $balances()->assertJsonPath('total', 230000);
        $this->pay([])->assertCreated()->assertJsonPath('voucher.amount', 230000)->assertJsonPath('voucher.members_count', 2);
        $this->pay([])->assertUnprocessable();
        $this->assertSame(0.0, $this->credit('dividends_payable'));
        $this->assertBooksAreRight();
    }

    public function test_uneven_amount_is_split_to_the_last_piaster(): void
    {
        $this->terms(100, 0);
        $this->cooperativePolicy();
        foreach (['أحمد', 'سارة', 'خالد'] as $name) {
            $this->buy($this->member($name), 1, '2025-01-01');
        }
        $this->profit('2025-06-01', 1000.01);

        $data = $this->draft($this->year->id)->assertCreated()->json('data');
        $this->assertEqualsWithDelta($data['members_amount'], array_sum(array_column($data['members'], 'amount')), 0.0001);
        $this->assertEqualsWithDelta(1000.01, array_sum(array_column($data['lines'], 'amount')) + $data['members_amount'], 0.0001);
        $this->approve($data['id'])->assertOk();
        $this->assertBooksAreRight();
    }

    public function test_legal_reserve_stops_at_capital_and_the_rest_goes_to_general_reserve(): void
    {
        $this->terms(100, 0);
        $this->cooperativePolicy();
        $this->buy($this->member('أحمد'), 10, '2025-01-01'); // رأس المال 1,000
        $this->profit('2025-06-01', 10000);                  // 15% = 1,500

        $lines = collect($this->draft($this->year->id)->assertCreated()->json('data.lines'))->pluck('amount', 'type');
        $this->assertEquals(1000, $lines['legal_reserve']);
        $this->assertEquals(500, $lines['general_reserve']);
    }

    public function test_deficit_is_carried_and_covered_next_year_before_any_distribution(): void
    {
        $this->terms(100, 0);
        $this->cooperativePolicy();
        $this->buy($this->member('أحمد'), 10, '2025-01-01');
        $this->loss('2025-06-01', 3000);

        $first = $this->draft($this->year->id)->assertCreated()->assertJsonPath('data.surplus', 0)->assertJsonPath('data.deficit_carried_forward', 3000)->json('data.id');
        $this->approve($first)->assertOk()->assertJsonPath('data.journal_entry_id', null);

        $this->profit('2026-02-01', 5000);
        $this->draft($this->nextYear->id)->assertCreated()
            ->assertJsonPath('data.deficit_brought_forward', 3000)
            ->assertJsonPath('data.surplus', 2000);
    }

    public function test_late_invoice_of_a_distributed_year_is_settled_in_the_next_one_once(): void
    {
        $this->terms(100, 0);
        $this->cooperativePolicy();
        $this->buy($this->member('أحمد'), 10, '2025-01-01');
        $this->profit('2025-06-01', 1000);
        $this->approve($this->draft($this->year->id)->json('data.id'))->assertOk();

        $this->loss('2025-12-20', 200);
        $this->profit('2026-02-01', 1000);
        $second = $this->draft($this->nextYear->id)->assertCreated()
            ->assertJsonPath('data.prior_adjustments', -200)
            ->assertJsonPath('data.surplus', 800)->json('data.id');
        $this->approve($second, ['entry_date' => '2026-12-31', 'decision_date' => '2026-12-31'])->assertOk();

        $third = $this->fiscalYear(2027);
        $this->profit('2027-02-01', 500);
        $this->draft($third->id)->assertCreated()->assertJsonPath('data.prior_adjustments', 0)->assertJsonPath('data.surplus', 500);
        $this->assertBooksAreRight('2027-12-31');
    }

    public function test_member_who_left_during_the_year_gets_nothing_and_midyear_transfer_is_split_by_months(): void
    {
        $this->terms(100, 0);
        $this->cooperativePolicy();
        [$ahmed, $sara, $omar] = [$this->member('أحمد'), $this->member('سارة'), $this->member('عمر')];
        $this->buy($ahmed, 10, '2025-01-01');
        $this->buy($sara, 10, '2025-01-01');
        $this->buy($omar, 10, '2025-01-01');

        $this->decide(['type' => 'transfer', 'member_id' => $ahmed->id, 'to_member_id' => $sara->id, 'shares_count' => 4, 'request_date' => '2025-07-01'], '2025-07-01');
        $this->decide(['type' => 'resignation', 'member_id' => $omar->id, 'request_date' => '2025-12-30'], '2025-12-30');
        $this->profit('2025-06-01', 1000);

        $members = collect($this->draft($this->year->id)->assertCreated()->json('data.members'))->pluck('share_months', 'member_id')->all();
        $this->assertEquals([$ahmed->id => 10 * 6 + 6 * 6, $sara->id => 10 * 6 + 14 * 6], $members);
    }

    public function test_draft_is_rejected_when_numbers_change_before_approval(): void
    {
        $this->agreedExample();
        $id = $this->draft($this->year->id)->json('data.id');
        $this->loss('2025-12-31', 50);

        $this->approve($id)->assertUnprocessable()->assertJsonValidationErrors('distribution');
        $this->assertSame($id, $this->draft($this->year->id)->assertOk()->json('data.id'));
        $this->approve($id)->assertOk();
    }

    public function test_share_movements_inside_a_distributed_year_are_locked(): void
    {
        [$ahmed] = $this->agreedExample();
        $this->approve($this->draft($this->year->id)->json('data.id'))->assertOk();

        $this->postJson('/api/shareholding/subscriptions', ['member_id' => $ahmed->id, 'date' => '2025-12-01', 'shares_count' => 1])->assertUnprocessable();
        $this->draft($this->year->id)->assertUnprocessable();
    }

    public function test_only_unpaid_distribution_can_be_cancelled(): void
    {
        [$ahmed] = $this->agreedExample();
        $id = $this->draft($this->year->id)->json('data.id');
        $this->approve($id)->assertOk();
        $cancel = fn () => $this->postJson("/api/shareholding/distributions/{$id}/cancel", ['reason' => 'خطأ', 'date' => '2026-02-01']);

        $this->pay(['member_ids' => [$ahmed->id], 'amount' => 1])->assertCreated();
        $cancel()->assertUnprocessable();

        app(\App\Modules\Accounting\Services\VoucherService::class)->unpostVoucher(\App\Modules\Accounting\Models\Voucher::latest('id')->first());
        $cancel()->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(0.0, $this->credit('dividends_payable'));
        $this->assertSame(0.0, round($this->retained->getCurrentBalance(), 2));
        $this->assertBooksAreRight();

        $this->draft($this->year->id)->assertCreated()->assertJsonPath('data.surplus', 400000);
        $this->assertSame(2, SurplusDistribution::count());
    }

    public function test_years_cannot_be_skipped(): void
    {
        $this->agreedExample();
        $this->approve($this->draft($this->year->id)->json('data.id'))->assertOk();

        $this->draft($this->fiscalYear(2027)->id)->assertUnprocessable()->assertJsonValidationErrors('fiscal_year_id');
    }

    public function test_new_fund_line_gets_its_own_account_and_expense_account_is_refused(): void
    {
        $line = ['name' => 'صندوق الزمالة', 'type' => 'fund', 'percent' => 5];
        $policy = ['name' => 'سياسة', 'effective_from' => '2025-01-01', 'decision_ref' => 'ق-3'];

        $this->postJson('/api/shareholding/policies', [...$policy, 'lines' => [$line + ['account_id' => $this->expense->id]]])->assertUnprocessable();
        $this->postJson('/api/shareholding/policies', [...$policy, 'lines' => [$line]])->assertCreated();
        $this->assertDatabaseHas('accounts', ['name' => 'صندوق الزمالة', 'type' => 'liability', 'is_transactional' => true]);
    }

    /**
     * ربح 700,000 بعد نصيب المشرفين، وخسارة 200,000، ومصروفات إدارية 100,000
     */
    protected function agreedExample(): array
    {
        $this->terms();
        $this->cooperativePolicy();
        [$ahmed, $sara, $khaled] = [$this->member('أحمد'), $this->member('سارة'), $this->member('خالد')];
        $this->buy($ahmed, 15, '2025-01-01');
        $this->buy($sara, 10, '2025-05-01');
        $this->buy($khaled, 1, '2025-02-01', 5000 + 5000);

        $this->profit('2025-06-01', 700000);
        $this->loss('2025-07-01', 200000);
        $this->loss('2025-08-01', 100000);

        return [$ahmed, $sara, $khaled];
    }

    protected function draft(int $yearId, array $data = [])
    {
        return $this->postJson('/api/shareholding/distributions', ['fiscal_year_id' => $yearId, ...$data]);
    }

    protected function approve(int $id, array $data = [])
    {
        return $this->postJson("/api/shareholding/distributions/{$id}/approve", ['decision_ref' => 'ج-1', 'decision_date' => '2026-01-15', 'entry_date' => '2026-01-15', ...$data]);
    }

    protected function pay(array $data)
    {
        return $this->postJson('/api/shareholding/distributions/pay-dividends', ['date' => '2026-01-20', 'box_id' => $this->box->id, ...$data]);
    }

    protected function decide(array $data, string $date): void
    {
        $id = $this->postJson('/api/shareholding/requests', $data)->assertCreated()->json('data.id');
        $this->postJson("/api/shareholding/requests/{$id}/approve", ['decision_ref' => 'م-1', 'decision_date' => $date])->assertOk();
    }
}
