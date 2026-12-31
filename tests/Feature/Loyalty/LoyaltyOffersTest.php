<?php

declare(strict_types=1);

namespace Tests\Feature\Loyalty;

use App\Modules\Loyalty\Models\OfferUse;
use App\Modules\Sales\Models\SalesInvoice;

class LoyaltyOffersTest extends LoyaltyTestCase
{
    public function test_gift_counts_complete_sets_and_tells_the_cashier_what_is_missing(): void
    {
        $offer = $this->giftOffer();

        $three = $this->quote([$this->line(3)]);
        $this->assertSame([150.0, []], [(float) $three['totals']['total'], $three['offers']]);
        $this->assertEquals(1, $three['suggestions'][0]['missing']);

        foreach ([4 => 150, 7 => 300, 8 => 300] as $quantity => $total) {
            $this->checkout([$this->line($quantity)])->assertCreated()->assertJsonPath('data.total_amount', $total);
        }

        $this->assertSame([1, 1, 2], OfferUse::orderBy('id')->pluck('times')->all());
        $this->assertSame([150.0, 20.0], [(float) OfferUse::first()->sales_amount, (float) OfferUse::first()->cost_amount]);
        $this->assertSame($offer->id, SalesInvoice::latest('id')->first()->items->first()->loyalty_offer_id);
    }

    public function test_price_per_piece_is_not_given_to_a_carton_and_a_carton_counts_its_pieces(): void
    {
        $this->offer(['discount_type' => 'amount', 'discount_value' => 2]);

        // خصم 2 للحبة: 24 للكرتون
        $carton = $this->line(1, null, 550, ['unit_id' => $this->carton->unit_id]);
        $this->assertEquals([526, 48], [$this->quote([$carton])['totals']['total'], $this->quote([$this->line(1)])['totals']['total']]);

        $this->giftOffer(11, ['name' => 'كرتون']);
        $quote = $this->quote([$carton]);
        $this->assertEqualsWithDelta(550 - round(550 / 12, 2), $quote['totals']['total'], 0.001);
        $this->pay($this->priced([$carton], $quote))->assertCreated();
    }

    public function test_segment_offer_covers_its_members_only_and_the_reason_is_shown(): void
    {
        $this->offer(['name' => 'للشركات', 'audience' => 'segments', 'segment_ids' => [$this->companies->id]]);
        $family = $this->member();
        $company = $this->member('0998765432', $this->companies, 'شركة النور');

        $guest = $this->quote([$this->line(2)]);
        $this->assertSame(['العرض للأعضاء فقط، والعميل غير مسجل.', null], [$guest['excluded'][0]['reason'], $guest['member']]);
        $this->assertSame('العرض لشريحة: شركات.', $this->quote([$this->line(2)], ['partner_id' => $family->partner_id])['excluded'][0]['reason']);
        $this->assertEquals(90, $this->quote([$this->line(2)], ['partner_id' => $company->partner_id])['totals']['total']);

        // من يرسل خصم العرض لغير أهله يُرفض
        $forged = $this->line(2, null, 50, ['discount_type' => 'fixed', 'discount_value' => 10, 'loyalty_offer_id' => 1]);
        $this->pay([$forged], ['partner_id' => $family->partner_id])->assertUnprocessable()->assertJsonValidationErrors('loyalty_quote');
        $this->assertSame(0, SalesInvoice::count());
    }

    public function test_code_is_case_insensitive_and_limited_to_its_uses(): void
    {
        $this->offer(['code' => 'EID', 'discount_value' => 50, 'max_uses' => 1]);

        $this->assertEquals(100, $this->quote([$this->line(2)])['totals']['total']);
        $this->assertSame([false, 'الكود غير صحيح أو انتهى عرضه.'], array_values(array_intersect_key($this->quote([$this->line(2)], ['offer_code' => 'NO'])['code'], ['valid' => 1, 'message' => 1])));

        $this->checkout([$this->line(2)], ['offer_code' => ' eid '])->assertCreated()->assertJsonPath('data.total_amount', 50);

        $second = $this->quote([$this->line(2)], ['offer_code' => 'EID']);
        $this->assertSame('انتهى العدد المتاح من العرض.', $second['code']['message']);
        $this->assertEquals(100, $second['totals']['total']);
    }

    public function test_the_best_offer_wins_and_a_manual_discount_is_left_alone(): void
    {
        $this->offer(['name' => 'عشرة', 'discount_value' => 10]);
        $this->offer(['name' => 'عشرون', 'discount_value' => 20]);

        $quote = $this->quote([$this->line(2), $this->line(1, $this->cola, 50, ['discount_type' => 'fixed', 'discount_value' => 5])]);

        $this->assertSame('عشرون', $quote['items'][0]['loyalty_offer_name']);
        $this->assertEquals([null, 5, 125], [$quote['items'][1]['loyalty_offer_id'], $quote['items'][1]['discount_value'], $quote['totals']['total']]);
    }

    public function test_suspended_cart_is_kept_at_original_price_and_repriced_when_paid(): void
    {
        $offer = $this->offer(['discount_value' => 20]);
        $items = [$this->line(2)];
        $priced = $this->priced($items, $this->quote($items));

        $draft = $this->postJson('/api/sales/invoices', [
            'channel' => 'pos', 'shift_id' => $this->posShift->id, 'partner_id' => $this->customer->id, 'items' => $priced,
        ])->assertCreated()->assertJsonPath('data.total_amount', 100)->json('data');

        $line = ['id' => $draft['items'][0]['id']] + $priced[0];
        $this->travel(1)->hours();
        $this->postJson("/api/loyalty/offers/{$offer->id}/stop")->assertOk();
        $this->travel(1)->minutes();

        // ما رآه الكاشير انتهى: يُطلب منه إعادة الحساب ولا يُحصَّل مبلغ آخر بصمت
        $this->putJson("/api/sales/invoices/{$draft['id']}", ['auto_post' => true, 'items' => [$line]])->assertUnprocessable()->assertJsonValidationErrors('loyalty_quote');
        $this->assertSame('draft', SalesInvoice::find($draft['id'])->status);

        $fresh = $this->priced([$line], $this->quote([$line]));
        $this->putJson("/api/sales/invoices/{$draft['id']}", ['auto_post' => true, 'items' => $fresh])->assertOk()->assertJsonPath('data.total_amount', 100);
    }

    public function test_table_order_merges_lines_and_gets_its_offer_when_paid(): void
    {
        $this->giftOffer();
        $table = $this->table();
        $order = fn (float $quantity, float $discount) => $this->postJson("/api/sales/tables/{$table->id}/assign-order", [
            'shift_id' => $this->posShift->id, 'items' => [$this->line($quantity, null, 50, ['discount_value' => $discount, 'loyalty_offer_id' => $discount > 0 ? 1 : null])],
        ])->assertSuccessful();

        $order(3, 0);
        $order(5, 50);
        $invoice = SalesInvoice::with('items')->sole();
        $this->assertSame([1, 8.0, 400.0], [$invoice->items->count(), (float) $invoice->items[0]->quantity, (float) $invoice->total_amount]);

        $line = ['id' => $invoice->items[0]->id] + $this->line(8);
        $paid = $this->priced([$line], $this->quote([$line], ['invoice_id' => $invoice->id]));
        $this->putJson("/api/sales/invoices/{$invoice->id}", ['auto_post' => true, 'items' => $paid])
            ->assertOk()->assertJsonPath('data.total_amount', 300)->assertJsonPath('data.posting_status', 'posted');
    }

    public function test_used_offer_keeps_its_content_and_can_be_copied(): void
    {
        $offer = $this->offer([]);
        $this->checkout([$this->line(2)])->assertCreated();
        $payload = [
            'name' => 'اسم جديد', 'type' => 'price', 'discount_type' => 'percentage', 'discount_value' => 10, 'audience' => 'everyone',
            'starts_at' => $offer->starts_at->toDateTimeString(), 'targets' => [['product_id' => $this->cola->id]],
        ];

        $this->putJson("/api/loyalty/offers/{$offer->id}", $payload)->assertOk()->assertJsonPath('data.name', 'اسم جديد');
        $this->putJson("/api/loyalty/offers/{$offer->id}", ['discount_value' => 30] + $payload)->assertUnprocessable();
        $this->deleteJson("/api/loyalty/offers/{$offer->id}")->assertUnprocessable();
        $this->postJson("/api/loyalty/offers/{$offer->id}/duplicate")->assertCreated()->assertJsonPath('data.status', 'scheduled');
        $this->postJson('/api/loyalty/offers/preview', $payload)->assertOk()->assertJsonStructure(['data' => ['rows', 'summary']]);
        $this->getJson('/api/loyalty/offers?status=active')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_invoice_sold_before_the_programme_is_quoted_without_offers(): void
    {
        $member = $this->member();
        config(['loyalty.enabled' => false]);
        $sold = $this->pay([$this->line(2)], ['partner_id' => $member->partner_id, 'payments' => $this->cash(100)])->assertCreated()->json('data');
        config(['loyalty.enabled' => true]);
        $this->offer(['discount_value' => 20]);

        $line = ['id' => $sold['items'][0]['id']] + $this->line(3);
        $quote = $this->quote([$line], ['invoice_id' => $sold['id'], 'offer_code' => 'EID']);

        $this->assertEquals([150, [], [], null, null], [$quote['totals']['total'], $quote['offers'], $quote['excluded'], $quote['code'], $quote['points']]);
        $this->assertSame($member->id, $quote['member']['id']);
        $this->putJson("/api/sales/invoices/{$sold['id']}", ['items' => $this->priced([$line], $quote), 'payments' => $this->cash(150)])
            ->assertOk()->assertJsonPath('data.total_amount', 150);
    }

    public function test_gift_product_is_fetched_by_its_number_with_the_terminal_price(): void
    {
        $url = "/api/sales/terminals/{$this->posShift->pos_terminal_id}/search";

        $this->getJson("{$url}?product_id={$this->cola->id}")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->cola->id)
            ->assertJsonPath('data.0.available_quantity', 1000)
            ->assertJsonStructure(['data' => [['resolved_price', 'matched_unit' => ['unit_id', 'resolved_price'], 'units']]]);

        $this->cola->update(['can_be_sold' => false]);
        $this->getJson("{$url}?product_id={$this->cola->id}")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_offer_with_any_product_is_saved_from_the_screen(): void
    {
        $this->postJson('/api/loyalty/offers', [
            'name' => 'خصم عام', 'type' => 'price', 'discount_type' => 'percentage', 'discount_value' => 5, 'audience' => 'everyone',
            'starts_at' => now()->subHour()->toDateTimeString(), 'ends_at' => now()->addDay()->toDateString(), 'targets' => [[]],
        ])->assertCreated();

        $this->assertEquals(95, $this->quote([$this->line(2)])['totals']['total']);
    }
}
