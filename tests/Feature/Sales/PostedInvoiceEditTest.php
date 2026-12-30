<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\BankAccount;
use App\Modules\Accounting\Models\Box;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Sales\Services\SalesReturnService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Kitchen\KitchenTestCase;

/**
 * تعديل وإلغاء مستندات المبيعات المرحّلة لكل العملاء (موديول الإنتاج مغلق)
 */
class PostedInvoiceEditTest extends KitchenTestCase
{
    protected Account $cash;
    protected Account $bankLedger;

    protected function setUp(): void
    {
        parent::setUp();

        config(['kitchen.enabled' => false]);
        $this->cash = Account::create(['code' => '11101', 'name' => 'الصندوق', 'type' => AccountType::ASSET, 'nature' => AccountNature::Debit, 'is_transactional' => true, 'is_active' => true]);
        $this->bankLedger = Account::create(['code' => '11102', 'name' => 'البنك', 'type' => AccountType::ASSET, 'nature' => AccountNature::Debit, 'is_transactional' => true, 'is_active' => true]);
    }

    public function test_editing_a_posted_invoice_replaces_its_entries_and_keeps_the_collection_on_its_day(): void
    {
        $invoice = $this->paidInvoice();
        $soldOn = now()->toDateString();
        $postedAt = $invoice->posted_at->toDateTimeString();
        $this->travel(3)->days();

        $edited = $this->edit($invoice, 6);

        $entries = $this->entries($invoice);
        $this->assertCount(2, $entries);
        $this->assertSame([$soldOn, $soldOn], $entries->map(fn (JournalEntry $entry): string => $entry->date->toDateString())->all());
        $this->assertSame([-300.0, 30.0, 200.0, 200.0], [
            $this->balance('sales_revenue'),$this->balance('sales_cogs'), round((float) $this->cash->getCurrentBalance(), 2), (float) $edited->paid_amount,
        ]);
        $this->assertSame(44.0, $this->warehouseStock($this->cola));
        $this->assertSame(['posted', $postedAt], [$edited->posting_status, $edited->posted_at->toDateTimeString()]);
    }

    public function test_cancelling_a_posted_invoice_removes_its_stock_and_entries(): void
    {
        $invoice = $this->paidInvoice();

        $this->postJson("/api/sales/invoices/{$invoice->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertCount(0, $this->entries($invoice));
        $this->assertSame([50.0, 0.0], [$this->warehouseStock($this->cola), round((float) $this->cash->getCurrentBalance(), 2)]);
    }

    public function test_cancelling_a_posted_return_removes_its_stock_and_entries(): void
    {
        $invoice = $this->paidInvoice();
        $service = app(SalesReturnService::class);
        $return = $service->create([
            'sales_invoice_id' => $invoice->id, 'partner_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'items' => [[
                'sales_invoice_item_id' => $invoice->items->first()->id, 'product_id' => $this->cola->id,
                'unit_id' => $this->piece->id, 'quantity' => 1, 'unit_price' => 50, 'item_condition' => 'good',
            ]],
        ], $this->adminUser->id);
        $return = $service->post($service->confirm($return, $this->adminUser->id), $this->adminUser->id);
        $this->assertSame(47.0, $this->warehouseStock($this->cola));

        $service->cancel($return, $this->adminUser->id);

        $this->assertSame(46.0, $this->warehouseStock($this->cola));
        $this->assertSame(0, JournalEntry::withTrashed()->where('reference_type', SalesReturn::class)->count());
        $this->assertCount(2, $this->entries($invoice));
    }

    public function test_invoice_of_a_closed_year_is_not_changed(): void
    {
        $invoice = $this->paidInvoice();
        FiscalYear::query()->update(['status' => FiscalYearStatus::Closed->value]);

        try {
            app(SalesInvoiceService::class)->cancel($invoice->fresh(), $this->adminUser->id);
            $this->fail('كان يجب رفض إلغاء فاتورة سنة مغلقة.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('date', $e->errors());
        }

        $this->assertSame('posted', $invoice->fresh()->posting_status);
        $this->assertCount(2, $this->entries($invoice));
        $this->assertSame(46.0, $this->warehouseStock($this->cola));
    }

    public function test_a_posted_entry_is_still_protected_from_direct_deletion(): void
    {
        $entry = $this->entries($this->paidInvoice())->first();

        $this->deleteJson("/api/accounting/journal-entries/{$entry->id}");

        $this->assertNotNull(JournalEntry::find($entry->id));
    }

    public function test_collection_on_a_posted_invoice_goes_to_the_account_of_its_box_or_bank(): void
    {
        $invoice = $this->sell(4, $this->cola);
        $payment = ['sales_invoice_id' => $invoice->id];

        $this->postJson('/api/sales/payments', $payment + ['payment_method' => 'cash', 'amount' => 120, 'box_id' => $this->box()->id])->assertCreated();
        $this->postJson('/api/sales/payments', $payment + ['payment_method' => 'bank_transfer', 'amount' => 80, 'bank_account_id' => $this->bank()->id])->assertCreated();

        $this->assertSame([120.0, 80.0, 0.0], [$this->balanceOf($this->cash), $this->balanceOf($this->bankLedger), $this->balance('sales_receivables')]);
    }

    public function test_refund_goes_out_of_the_account_of_its_box_or_bank_before_and_after_posting(): void
    {
        $invoice = $this->paidInvoice();
        $service = app(SalesReturnService::class);
        $return = $service->create([
            'sales_invoice_id' => $invoice->id, 'partner_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'items' => [[
                'sales_invoice_item_id' => $invoice->items->first()->id, 'product_id' => $this->cola->id,
                'unit_id' => $this->piece->id, 'quantity' => 2, 'unit_price' => 50, 'item_condition' => 'good',
            ]],
        ], $this->adminUser->id);
        $refund = ['sales_return_id' => $return->id];

        // ما سُجّل قبل الترحيل يُرحّل معه، وما بعده يُرحّل فوراً
        $this->postJson('/api/sales/return-payments', $refund + ['payment_method' => 'bank_transfer', 'amount' => 30, 'bank_account_id' => $this->bank()->id])->assertCreated();
        $service->post($service->confirm($return->fresh(), $this->adminUser->id), $this->adminUser->id);
        $this->postJson('/api/sales/return-payments', $refund + ['payment_method' => 'cash', 'amount' => 70, 'box_id' => $this->box()->id])->assertCreated();

        $this->assertSame([130.0, -30.0, 0.0], [$this->balanceOf($this->cash), $this->balanceOf($this->bankLedger), $this->balance('sales_receivables')]);
    }

    private function box(): Box
    {
        return Box::create(['name' => 'صندوق المطعم', 'account_id' => $this->cash->id, 'currency_id' => Currency::value('id'), 'is_active' => true]);
    }

    private function bank(): BankAccount
    {
        return BankAccount::create([
            'bank_name' => 'بنك', 'account_name' => 'جاري', 'account_number' => '100', 'account_id' => $this->bankLedger->id, 'currency_id' => Currency::value('id'), 'is_active' => true,
        ]);
    }

    private function balanceOf(Account $account): float
    {
        return round((float) $account->getCurrentBalance(), 2);
    }

    /** 4 كولا بسعر 50 مدفوعة نقداً */
    private function paidInvoice(): SalesInvoice
    {
        $box = $this->box();

        return $this->sell(4, $this->cola, ['payments' => [['payment_method' => 'cash', 'amount' => 200, 'box_id' => $box->id]]]);
    }

    private function edit(SalesInvoice $invoice, float $quantity): SalesInvoice
    {
        $item = $invoice->items->first();

        return app(SalesInvoiceService::class)->update($invoice->fresh(), ['items' => [
            ['id' => $item->id, 'product_id' => $item->product_id, 'unit_id' => $item->unit_id, 'quantity' => $quantity, 'unit_price' => 50],
        ]], $this->adminUser->id);
    }

    /** @return Collection<int, JournalEntry> */
    private function entries(SalesInvoice $invoice): Collection
    {
        return JournalEntry::withTrashed()->where('reference_type', SalesInvoice::class)->where('reference_id', $invoice->id)->orderBy('id')->get();
    }
}
