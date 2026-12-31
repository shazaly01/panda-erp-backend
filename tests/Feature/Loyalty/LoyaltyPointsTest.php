<?php

declare(strict_types=1);

namespace Tests\Feature\Loyalty;

use App\Models\User;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Loyalty\Models\Level;
use App\Modules\Loyalty\Models\LoyaltySettings;
use App\Modules\Loyalty\Models\Member;
use App\Modules\Loyalty\Models\OfferUse;
use App\Modules\Loyalty\Services\LoyaltyInstaller;
use App\Modules\Sales\Models\SalesInvoice;
use Laravel\Sanctum\Sanctum;

class LoyaltyPointsTest extends LoyaltyTestCase
{
    public function test_member_earns_with_the_level_he_had_and_is_upgraded_after(): void
    {
        Level::where('name', 'فضي')->update(['threshold' => 300, 'is_active' => true]);
        $member = $this->member();
        $this->assertTrue($member->isPotential());

        $first = $this->checkout([$this->line(7)], ['partner_id' => $member->partner_id])->assertCreated();
        $this->assertEquals([3.5, 3.5], [$first->json('data.loyalty.points_earned'), $first->json('data.loyalty.points_balance')]);
        $this->assertSame(['فضي', false], [$member->fresh()->level->name, $member->fresh()->isPotential()]);

        $quote = $this->quote([$this->line(2)], ['partner_id' => $member->partner_id]);
        $this->assertEquals(1.5, $quote['points']['will_earn']);
        $this->checkout([$this->line(2)], ['partner_id' => $member->partner_id])->assertCreated();
        $this->assertSame(5.0, $this->points($member));
    }

    public function test_credit_sale_walk_in_customer_and_daily_limit_earn_nothing(): void
    {
        $member = $this->member();

        $this->pay([$this->line(2)], ['partner_id' => $member->partner_id])->assertCreated()
            ->assertJsonPath('data.loyalty.earn_blocked', 'الفاتورة غير المسددة بالكامل لا تكسب نقاطاً.');
        $this->checkout([$this->line(2)])->assertCreated()->assertJsonPath('data.loyalty', null);
        $this->assertSame(0.0, $this->points($member));

        LoyaltySettings::current()->update(['daily_earning_invoices' => 1]);
        $this->checkout([$this->line(2)], ['partner_id' => $member->partner_id])->assertCreated();
        $this->assertNotNull($this->quote([$this->line(2)], ['partner_id' => $member->partner_id])['points']['earn_blocked']);
        $this->checkout([$this->line(2)], ['partner_id' => $member->partner_id])->assertCreated();
        $this->assertSame(1.0, $this->points($member));
    }

    public function test_paying_with_points_needs_a_supervisor_and_settles_the_customer(): void
    {
        $member = $this->member();
        $this->give($member, 20);
        $supervisor = $this->supervisor();
        $items = [$this->line(4)];

        $quote = $this->quote($items, ['partner_id' => $member->partner_id, 'points_amount' => 60]);
        $this->assertEquals([100, true, 12], [$quote['points']['max_amount'], $quote['points']['approval_required'], $quote['points']['points_needed']]);

        $payments = fn (float $points, ?string $token): array => ['partner_id' => $member->partner_id, 'payments' => [
            ['payment_method' => 'points', 'amount' => $points, 'approval_token' => $token], ...$this->cash(200 - $points),
        ]];

        $this->pay($items, $payments(60, null))->assertUnprocessable()->assertJsonValidationErrors('approval_token');
        $token = $this->approval($supervisor, $member, 60)->assertCreated()->json('data.approval_token');
        $this->pay($items, $payments(70, $token))->assertUnprocessable();
        $this->pay($items, $payments(120, $token))->assertUnprocessable()->assertJsonValidationErrors('payments');
        $this->assertSame([20.0, 0], [$this->points($member), SalesInvoice::count()]);

        // 60 بـ12 نقطة، ويكسب عن 140 الباقية
        $invoice = $this->pay($items, $payments(60, $token))->assertCreated()
            ->assertJsonPath('data.points_amount', 60)->assertJsonPath('data.payment_status', 'paid');
        $this->assertSame(9.4, $this->points($member));
        $this->assertSame([60.0, 140.0], [$this->mapped(LoyaltyInstaller::LIABILITY_KEY), $this->balance('sales_receivables')]);

        $this->pay($items, $payments(20, $token))->assertUnprocessable()->assertJsonValidationErrors('approval_token');
        $this->getJson("/api/sales/shifts/{$this->posShift->id}/reconcile")->assertOk()->assertJsonPath('data.points_sales', 60)->assertJsonPath('data.net_cash', 0);

        $public = $this->getJson('/api/sales/invoices/public/' . $invoice->json('data.uuid'))->assertOk();
        $this->assertEquals(12, $public->json('data.loyalty.points_redeemed'));
        $this->assertArrayNotHasKey('points_balance', $public->json('data.loyalty'));
    }

    public function test_wrong_pin_is_counted_and_locks_and_nobody_approves_for_himself(): void
    {
        $member = $this->member();
        $supervisor = $this->supervisor();

        $this->approval($this->adminUser, $member, 10)->assertUnprocessable()->assertJsonValidationErrors('supervisor_id');
        $this->approval(User::factory()->create(), $member, 10)->assertUnprocessable()->assertJsonValidationErrors('supervisor_id');
        $this->getJson('/api/loyalty/approvers')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.has_pin', true);

        for ($i = 0; $i < 5; $i++) {
            $this->approval($supervisor, $member, 10, '9999')->assertUnprocessable()->assertJsonValidationErrors('pin');
        }
        $this->approval($supervisor, $member, 10)->assertUnprocessable();
        $this->travel(16)->minutes();
        $this->approval($supervisor, $member, 10)->assertCreated();
    }

    public function test_editing_a_posted_invoice_keeps_its_offer_and_records_the_difference_only(): void
    {
        $offer = $this->offer(['discount_value' => 20]);
        $member = $this->member();
        $invoice = $this->checkout([$this->line(5)], ['partner_id' => $member->partner_id])->assertCreated()->json('data');
        $this->assertSame(2.0, $this->points($member));

        $this->travel(2)->days();
        $this->postJson("/api/loyalty/offers/{$offer->id}/stop")->assertOk();
        $this->offer(['name' => 'جديد', 'discount_value' => 90]);
        LoyaltySettings::current()->update(['earn_points' => 9]);

        $line = ['id' => $invoice['items'][0]['id'], 'discount_type' => 'fixed', 'discount_value' => $invoice['items'][0]['discount_value']] + $this->line(10);
        $quote = $this->quote([$line], ['invoice_id' => $invoice['id']]);
        $this->assertEquals(400, $quote['totals']['total']);
        $this->putJson("/api/sales/invoices/{$invoice['id']}", ['items' => $this->priced([$line], $quote), 'payments' => $this->cash(400)])
            ->assertOk()->assertJsonPath('data.total_amount', 400);

        $this->assertSame([4.0, 1, 100.0], [$this->points($member), OfferUse::count(), (float) OfferUse::sole()->discount_amount]);
    }

    public function test_invoice_sold_with_an_offer_can_still_be_edited_after_the_module_is_switched_off(): void
    {
        $plain = $this->checkout([$this->line(1)])->assertCreated()->json('data');
        $this->offer(['discount_value' => 20]);
        $member = $this->member();
        $sold = $this->checkout([$this->line(5)], ['partner_id' => $member->partner_id])->assertCreated()->json('data');
        $walkIn = $this->checkout([$this->line(5)])->assertCreated()->json('data');
        config(['loyalty.enabled' => false]);
        $before = $this->pay([$this->line(2)], ['payments' => $this->cash(100)])->assertCreated()->json('data');

        foreach ([$sold, $walkIn] as $invoice) {
            $this->getJson("/api/sales/invoices/{$invoice['id']}")->assertOk()->assertJsonPath('data.has_loyalty', true);
            $line = ['id' => $invoice['items'][0]['id'], 'discount_type' => 'fixed', 'discount_value' => $invoice['items'][0]['discount_value']] + $this->line(10);
            $this->putJson("/api/sales/invoices/{$invoice['id']}", ['items' => [$line], 'payments' => $this->cash(450)])->assertUnprocessable()->assertJsonValidationErrors('loyalty_quote');

            $quote = $this->quote([$line], ['invoice_id' => $invoice['id']]);
            $this->assertEquals(400, $quote['totals']['total']);
            $this->putJson("/api/sales/invoices/{$invoice['id']}", ['items' => $this->priced([$line], $quote), 'payments' => $this->cash(400)])
                ->assertOk()->assertJsonPath('data.total_amount', 400);
        }
        $this->assertSame(4.0, $this->points($member));

        // غير ذلك يبقى مغلقاً: سلة جديدة، وفاتورة بيعت بعد الإغلاق، ومسودة، وملغاة، وبقية المسارات
        $this->getJson("/api/sales/invoices/{$before['id']}")->assertOk()->assertJsonPath('data.has_loyalty', false);
        $draft = $this->postJson('/api/sales/invoices', [
            'channel' => 'pos', 'shift_id' => $this->posShift->id, 'partner_id' => $this->customer->id, 'items' => [$this->line(1)],
        ])->assertCreated()->json('data');
        $this->postJson("/api/sales/invoices/{$plain['id']}/cancel")->assertOk();
        foreach ([null, $before['id'], $draft['id'], $plain['id'], 999999] as $invoiceId) {
            $this->postJson('/api/loyalty/quote', ['items' => [$this->line(1)], 'invoice_id' => $invoiceId])->assertNotFound()->assertJsonPath('code', 'loyalty_disabled');
        }
        $this->getJson('/api/loyalty/offers?invoice_id=' . $sold['id'])->assertNotFound();
    }

    public function test_correcting_the_customer_moves_the_points_and_cancelling_returns_everything(): void
    {
        $sara = $this->member();
        $ali = $this->member('0998765432', $this->companies, 'علي');
        $invoice = $this->checkout([$this->line(4)], ['partner_id' => $sara->partner_id])->assertCreated()->json('data');

        $this->putJson("/api/sales/invoices/{$invoice['id']}", ['partner_id' => $ali->partner_id])->assertOk();
        $this->assertSame([0.0, 2.0, true], [$this->points($sara), $this->points($ali), $sara->fresh()->isPotential()]);

        $this->postJson("/api/sales/invoices/{$invoice['id']}/cancel")->assertOk();
        $this->assertSame([0.0, true], [$this->points($ali), $ali->fresh()->isPotential()]);
    }

    public function test_cancelling_returns_spent_points_and_a_points_invoice_keeps_its_customer(): void
    {
        LoyaltySettings::current()->update(['approval_mode' => 'above', 'approval_above' => 100]);
        $sara = $this->member();
        $ali = $this->member('0998765432', null, 'علي');
        $this->give($sara, 10);
        $invoice = $this->pay([$this->line(4)], ['partner_id' => $sara->partner_id, 'payments' => [['payment_method' => 'points', 'amount' => 50], ...$this->cash(150)]])
            ->assertCreated()->json('data');
        $this->assertSame(1.5, $this->points($sara));

        // إعادة الترحيل بلا زيادة لا تطلب موافقة ولا رصيداً جديداً
        $this->putJson("/api/sales/invoices/{$invoice['id']}", ['notes' => 'ملاحظة'])->assertOk()->assertJsonPath('data.points_amount', 50);
        $this->putJson("/api/sales/invoices/{$invoice['id']}", ['partner_id' => $ali->partner_id])->assertUnprocessable()->assertJsonValidationErrors('partner_id');
        $this->assertSame(1.5, $this->points($sara));

        $this->deleteJson("/api/sales/invoices/{$invoice['id']}")->assertOk();
        $this->assertSame([10.0, 0.0], [$this->points($sara), $this->liability()]);
    }

    public function test_daily_run_expires_oldest_unspent_points_and_books_yesterday(): void
    {
        LoyaltySettings::current()->update(['expiry_months' => 1]);
        $member = $this->member();
        $this->give($member, 10);

        $this->travel(1)->days();
        $this->artisan('loyalty:daily')->assertSuccessful();
        $this->artisan('loyalty:daily')->assertSuccessful();
        $entry = JournalEntry::where('source', 'loyalty')->sole();
        $this->assertSame([now()->subDay()->toDateString(), 50.0, 50.0], [$entry->date->toDateString(), $this->liability(), $this->mapped(LoyaltyInstaller::EXPENSE_KEY)]);

        $this->travel(20)->days();
        $this->checkout([$this->line(2)], ['partner_id' => $member->partner_id])->assertCreated();
        $this->travel(15)->days();
        $this->artisan('loyalty:daily')->assertSuccessful();
        $this->assertSame(1.0, $this->points($member));

        $this->travel(1)->days();
        $this->artisan('loyalty:daily')->assertSuccessful();
        $this->assertSame(5.0, $this->liability());
    }

    public function test_members_are_unique_by_phone_and_transfer_waits(): void
    {
        $member = $this->member('0912345678');

        $this->postJson('/api/loyalty/members', ['phone' => '+249 91 234 5678', 'name' => 'أخرى', 'segment_id' => $this->companies->id])->assertUnprocessable();
        $this->getJson('/api/loyalty/members/lookup?phone=00249912345678')->assertOk()->assertJsonPath('data.member.id', $member->id);
        $this->postJson('/api/loyalty/members/bulk', ['partner_ids' => [$this->customer->id, $member->partner_id], 'segment_id' => $this->families->id])
            ->assertOk()->assertJsonPath('data.enrolled', 0)->assertJsonCount(2, 'data.skipped');

        $transfer = fn (int $segmentId) => $this->postJson("/api/loyalty/members/{$member->id}/transfer", ['segment_id' => $segmentId, 'reason' => 'أصبح شركة']);
        $transfer($this->companies->id)->assertOk();
        $transfer($this->families->id)->assertUnprocessable();
        $this->travel(31)->days();
        $transfer($this->families->id)->assertOk();
        $this->getJson("/api/loyalty/members/{$member->id}")->assertOk()->assertJsonCount(2, 'data.transfers');

        $this->postJson("/api/loyalty/members/{$member->id}/adjust", ['points' => -5, 'reason' => 'خطأ'])->assertUnprocessable();
        $this->getJson("/api/loyalty/members/{$member->id}/points")->assertOk();
        $this->getJson('/api/loyalty/members?search=0912345678')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame(1, Member::count());
    }

    public function test_reports_show_offer_result_liability_and_what_needs_review(): void
    {
        $this->offer(['discount_value' => 20]);
        $member = $this->member();
        for ($i = 0; $i < 3; $i++) {
            $this->checkout([$this->line(5)], ['partner_id' => $member->partner_id])->assertCreated();
        }
        $this->give($member, 4);

        $offers = $this->getJson('/api/loyalty/reports/offers')->assertOk()->json('data.0');
        $this->assertEquals([3, 150, 600, 75, 525, 'عائلات'], [$offers['invoices'], $offers['discount'], $offers['sales'], $offers['cost'], $offers['profit'], $offers['segments'][0]['segment_name']]);
        $this->getJson('/api/loyalty/reports/liability')->assertOk()->assertJsonPath('data.outstanding_points', 10)->assertJsonPath('data.period.adjust', 4);
        $this->getJson('/api/loyalty/reports/review')->assertOk()->assertJsonPath('data.repeated_invoices.0.invoices', 3)->assertJsonCount(1, 'data.adjustments');
    }

    public function test_cashier_serves_customers_without_managing_the_program(): void
    {
        $cashier = User::factory()->create();
        \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'sales.invoices.create', 'guard_name' => 'api']);
        $cashier->givePermissionTo('sales.invoices.create');
        Sanctum::actingAs($cashier);

        $this->quote([$this->line(1)]);
        foreach (['members', 'offers', 'settings', 'reports/offers'] as $path) {
            $this->getJson("/api/loyalty/{$path}")->assertForbidden();
        }
        $this->putJson('/api/loyalty/my-pin', ['pin' => '1234', 'pin_confirmation' => '1234', 'password' => 'password'])->assertForbidden();
    }

    public function test_standard_invoice_has_no_offers_or_points_but_marks_an_actual_customer(): void
    {
        $this->offer(['discount_value' => 20]);
        $member = $this->member();
        $invoice = $this->sell(2, $this->cola, ['partner_id' => $member->partner_id]);

        $this->assertSame([100.0, 0.0, false], [(float) $invoice->total_amount, $this->points($member), $member->fresh()->isPotential()]);

        $this->postJson("/api/sales/invoices/{$invoice->id}/cancel")->assertOk();
        $this->assertTrue($member->fresh()->isPotential());
    }

    public function test_selling_is_unchanged_when_the_module_is_off(): void
    {
        $this->offer(['discount_value' => 20]);
        $member = $this->member();
        config(['loyalty.enabled' => false]);

        $this->postJson('/api/loyalty/quote', ['items' => [$this->line(1)]])->assertNotFound();
        $this->pay([$this->line(2)], ['partner_id' => $member->partner_id, 'payments' => $this->cash(100)])->assertCreated()
            ->assertJsonPath('data.total_amount', 100)->assertJsonPath('data.loyalty', null);
        $this->pay([$this->line(2)], ['partner_id' => $member->partner_id, 'payments' => [['payment_method' => 'points', 'amount' => 10]]])->assertUnprocessable();
        $this->assertSame(0.0, $this->points($member));
    }
}
