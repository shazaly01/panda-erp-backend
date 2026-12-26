<?php

declare(strict_types=1);

namespace Tests\Feature\Shareholding;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\Subledger\SubledgerService;
use App\Modules\Shareholding\Enums\MemberStatus;
use App\Modules\Shareholding\Models\Member;
use App\Modules\Shareholding\Models\ShareCertificate;

class MemberRequestTest extends ShareholdingTestCase
{
    protected Member $ahmed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->terms();
        $this->ahmed = $this->member('أحمد');
        $this->buy($this->ahmed, 5, '2025-01-01');
    }

    public function test_transfer_moves_shares_with_their_serials_and_charges_new_member_the_fee(): void
    {
        $sara = $this->member('سارة');
        $id = $this->request(['type' => 'transfer', 'to_member_id' => $sara->id, 'shares_count' => 2]);
        $this->approve($id)->assertOk()->assertJsonPath('data.paid_value', 23000);

        $this->assertSame(3, $this->ahmed->sharesBalance());
        $this->assertSame(2, $sara->sharesBalance());
        $this->assertSame(MemberStatus::Active, $sara->refresh()->status);
        $this->assertSame([[1, 3, $this->ahmed->id], [4, 5, $sara->id]], ShareCertificate::active()->orderBy('serial_from')->get()->map(fn ($c) => [$c->serial_from, $c->serial_to, $c->member_id])->all());
        $this->assertSame(5000.0, (float) $sara->subscriptions()->first()->entry_fee);
        $this->assertSame(23000.0, app(SubledgerService::class)->balance(SubledgerType::ShareCapital, $sara->id));
        $this->assertBooksAreRight();
    }

    public function test_more_shares_than_owned_cannot_be_transferred(): void
    {
        $this->postJson('/api/shareholding/requests', [
            'type' => 'transfer', 'member_id' => $this->ahmed->id, 'to_member_id' => $this->member('سارة')->id, 'shares_count' => 6, 'request_date' => '2025-03-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('shares_count');
    }

    public function test_resignation_refunds_what_was_paid_within_a_year(): void
    {
        $id = $this->request(['type' => 'resignation']);
        $this->getJson("/api/shareholding/requests/{$id}")->assertOk()->assertJsonPath('data.decision_due_date', '2025-09-01');

        $this->approve($id, ['settlement_amount' => 60000])->assertUnprocessable()->assertJsonValidationErrors('settlement_amount');
        $this->assertSame(5, $this->ahmed->sharesBalance());

        $this->approve($id)->assertOk()
            ->assertJsonPath('data.settlement_amount', 57500)
            ->assertJsonPath('data.settlement_due_date', '2026-03-01');

        $this->assertSame(MemberStatus::Left, $this->ahmed->refresh()->status);
        $this->assertSame(0, $this->ahmed->sharesBalance());
        $this->assertSame(57500.0, $this->credit('redemption_payable'));
        $this->assertBooksAreRight();

        $this->postJson("/api/shareholding/requests/{$id}/pay", ['amount' => 20000, 'date' => '2025-05-01', 'box_id' => $this->box->id])->assertOk();
        $this->postJson("/api/shareholding/requests/{$id}/pay", ['date' => '2025-06-01', 'box_id' => $this->box->id])->assertOk()->assertJsonPath('voucher.amount', 37500);
        $this->postJson("/api/shareholding/requests/{$id}/pay", ['date' => '2025-06-01', 'box_id' => $this->box->id])->assertUnprocessable();

        $this->assertSame(0.0, $this->credit('redemption_payable'));
        $this->assertBooksAreRight();
    }

    public function test_death_refunds_heirs_the_same_way(): void
    {
        $this->approve($this->request(['type' => 'death']))->assertOk()->assertJsonPath('data.settlement_amount', 57500);
        $this->assertBooksAreRight();
    }

    public function test_expelled_member_is_only_suspended_until_a_separate_decision(): void
    {
        $id = $this->request(['type' => 'expulsion']);
        $this->approve($id)->assertOk()->assertJsonPath('data.status', 'approved');

        $this->assertSame(MemberStatus::Suspended, $this->ahmed->refresh()->status);
        $this->assertSame(5, $this->ahmed->sharesBalance());

        $this->postJson("/api/shareholding/requests/{$id}/settle", ['decision_ref' => 'م-2', 'decision_date' => '2025-04-01'])->assertUnprocessable();
        $this->postJson("/api/shareholding/requests/{$id}/settle", ['decision_ref' => 'م-2', 'decision_date' => '2025-04-01', 'settlement_amount' => 50000])
            ->assertOk()->assertJsonPath('data.status', 'settled');

        // 5,000 رسوم دخول سابقة + 7,500 لم تُرد
        $this->assertSame(12500.0, $this->credit('legal_reserve'));
        $this->assertSame(50000.0, $this->credit('redemption_payable'));
        $this->assertBooksAreRight();
    }

    public function test_returning_member_pays_the_fee_again(): void
    {
        $this->approve($this->request(['type' => 'resignation']))->assertOk();
        $this->buy($this->ahmed, 1, '2025-06-01');

        $this->assertSame(MemberStatus::Active, $this->ahmed->refresh()->status);
        $this->assertSame('2025-06-01', $this->ahmed->joined_at->toDateString());
        $this->assertSame(10000.0, $this->credit('legal_reserve'));
        $this->assertBooksAreRight();
    }

    public function test_receipt_of_a_member_who_left_cannot_be_changed(): void
    {
        $voucher = Voucher::latest('id')->first();
        $this->approve($this->request(['type' => 'resignation']))->assertOk();

        $this->assertThrows(fn () => app(\App\Modules\Accounting\Services\VoucherService::class)->unpostVoucher($voucher));
        $this->assertBooksAreRight();
    }

    public function test_indebted_member_cannot_transfer(): void
    {
        $receivable = $this->account('11201', 'العملاء', AccountType::ASSET, AccountNature::Debit, true, '1');
        $receivable->update(['subledger_type' => 'receivable']);
        $partner = \App\Modules\Core\Models\Partner::create([
            'name' => 'أحمد', 'type' => 'person', 'partner_code' => 'C-1', 'is_customer' => true, 'status' => 'active',
        ]);
        $this->ahmed->update(['partner_id' => $partner->id]);

        $service = app(\App\Modules\Accounting\Services\JournalEntryService::class);
        $service->postEntry($service->createEntry(new \App\Modules\Accounting\DTO\JournalEntryDto(
            date: '2025-01-05',
            details: [
                new \App\Modules\Accounting\DTO\JournalEntryDetailDto(account_id: $receivable->id, debit: 1000.0, credit: 0.0, party_type: 'partner', party_id: (string) $partner->id),
                new \App\Modules\Accounting\DTO\JournalEntryDetailDto(account_id: $this->revenue->id, debit: 0.0, credit: 1000.0),
            ],
            description: 'بيع آجل',
            currency_id: $this->currency->id,
        )));

        $id = $this->request(['type' => 'transfer', 'to_member_id' => $this->member('سارة')->id, 'shares_count' => 1]);
        $this->approve($id)->assertUnprocessable()->assertJsonValidationErrors('member_id');
    }

    public function test_rejected_request_changes_nothing(): void
    {
        $id = $this->request(['type' => 'resignation']);
        $this->postJson("/api/shareholding/requests/{$id}/reject", ['decision_notes' => 'عليه التزامات'])->assertOk()->assertJsonPath('data.status', 'rejected');

        $this->assertSame(5, $this->ahmed->sharesBalance());
        $this->approve($id)->assertUnprocessable();
    }

    protected function request(array $data): int
    {
        return $this->postJson('/api/shareholding/requests', ['member_id' => $this->ahmed->id, 'request_date' => '2025-03-01', ...$data])->assertCreated()->json('data.id');
    }

    protected function approve(int $id, array $data = [])
    {
        return $this->postJson("/api/shareholding/requests/{$id}/approve", ['decision_ref' => 'م-1', 'decision_date' => '2025-03-01', ...$data]);
    }
}
