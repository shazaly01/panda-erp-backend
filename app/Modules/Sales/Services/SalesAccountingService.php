<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Modules\Accounting\DTO\JournalEntryDetailDto;
use App\Modules\Accounting\DTO\JournalEntryDto;
use App\Modules\Accounting\Enums\EntrySource;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\AccountMappingService;
use App\Modules\Accounting\Services\JournalEntryService;
use App\Modules\Accounting\Services\Subledger\PartnerAccountResolver;
use App\Modules\Core\Models\Partner;
use App\Modules\Loyalty\Services\LoyaltyInstaller;
use App\Modules\Loyalty\Services\SaleLoyaltyService;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesInvoicePayment;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Models\SalesReturnPayment;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class SalesAccountingService
{
    public function __construct(
        protected JournalEntryService $journalEntryService,
        protected AccountMappingService $accountMappingService,
        protected PartnerAccountResolver $partnerAccountResolver
    ) {}

    public function createInvoiceJournalEntry(SalesInvoice $invoice): ?JournalEntry
    {
        $invoice->loadMissing(['items.product', 'partner']);

        $costCenterId = $invoice->cost_center_id ? (int) $invoice->cost_center_id : null;
        $currencyId = $this->resolveCurrencyId($invoice->currency_id ? (int) $invoice->currency_id : null);

        $receivableAccountId = $this->partnerAccountResolver->receivableAccountId($invoice->partner);
        $revenueAccountId = $this->resolveAccountId('sales_revenue', '4101');
        $taxVatOutputAccountId = $this->resolveAccountId('tax_vat_output', '21201');
        $discountAllowedAccountId = $this->resolveAccountId('sales_discount_allowed', '4103');
        $cogsAccountId = $this->resolveAccountId('sales_cogs', '5101');
        $inventoryAssetAccountId = $this->resolveAccountId('inventory_asset', '11301');

        $details = [];

        // 1. الطرف المدين: استحقاق العميل (الذمم المدينة) بإجمالي الفاتورة
        $totalAmount = round((float) $invoice->total_amount, 4);
        if ($totalAmount > 0) {
            $customerName = $invoice->partner?->name ?? 'عميل نقدي';
            $details[] = new JournalEntryDetailDto(
                account_id: $receivableAccountId,
                debit: $totalAmount,
                credit: 0.0,
                description: "استحقاق مبيعات للعميل ({$customerName}) - فاتورة رقم: {$invoice->invoice_number}",
                party_type: Partner::class,
                party_id: (string) $invoice->partner_id
            );
        }

        // 2. الطرف المدين: الخصم المسموح به للعميل إن وجد (حساب قائمة دخل مرتبط بمركز التكلفة)
        $discountAmount = round((float) $invoice->discount_amount, 4);
        if ($discountAmount > 0) {
            $details[] = new JournalEntryDetailDto(
                account_id: $discountAllowedAccountId,
                debit: $discountAmount,
                credit: 0.0,
                cost_center_id: $costCenterId,
                description: "خصم مسموح به - فاتورة مبيعات رقم: {$invoice->invoice_number}"
            );
        }

        // 3. الطرف الدائن: إيرادات المبيعات بقيمة المجموع قبل الخصم والضريبة (حساب قائمة دخل مرتبط بمركز التكلفة)
        $subtotal = round((float) $invoice->subtotal, 4);
        if ($subtotal > 0) {
            $details[] = new JournalEntryDetailDto(
                account_id: $revenueAccountId,
                debit: 0.0,
                credit: $subtotal,
                cost_center_id: $costCenterId,
                description: "إيراد مبيعات - فاتورة رقم: {$invoice->invoice_number}"
            );
        }

        // 4. الطرف الدائن: ضريبة القيمة المضافة للمخرجات (المبيعات)
        $vatAmount = round((float) $invoice->vat_amount, 4);
        if ($vatAmount > 0) {
            $details[] = new JournalEntryDetailDto(
                account_id: $taxVatOutputAccountId,
                debit: 0.0,
                credit: $vatAmount,
                description: "ضريبة القيمة المضافة للمخرجات - فاتورة رقم: {$invoice->invoice_number}"
            );
        }

        // 5. الطرف الدائن: رسوم الخدمة ورسوم التوصيل إن وجدت (حسابات قائمة دخل مرتبطة بمركز التكلفة)
        $serviceCharge = round((float) $invoice->service_charge, 4);
        if ($serviceCharge > 0) {
            $details[] = new JournalEntryDetailDto(
                account_id: $revenueAccountId,
                debit: 0.0,
                credit: $serviceCharge,
                cost_center_id: $costCenterId,
                description: "إيراد رسوم خدمة - فاتورة رقم: {$invoice->invoice_number}"
            );
        }

        $deliveryFee = round((float) $invoice->delivery_fee, 4);
        if ($deliveryFee > 0) {
            $details[] = new JournalEntryDetailDto(
                account_id: $revenueAccountId,
                debit: 0.0,
                credit: $deliveryFee,
                cost_center_id: $costCenterId,
                description: "إيراد رسوم توصيل - فاتورة رقم: {$invoice->invoice_number}"
            );
        }

        // 6. قيد تكلفة البضاعة المباعة والمخزون (للأصناف التي يترتب عليها خصم مخزني فقط)
        $totalCost = 0.0;
        foreach ($invoice->items as $item) {
            // أصناف أقسام المطبخ: موادها حُمّلت مصروفاً عند صرفها للقسم، فتكلفتها هنا تكرار
            if ($item->kitchen_section_id !== null || ($item->product && $item->product->skipsStockTracking())) {
                continue;
            }
            $totalCost += ((float) $item->cost_price * (float) $item->quantity);
        }
        $totalCost = round($totalCost, 4);

        if ($totalCost > 0) {
            // مدين: تكلفة البضاعة المباعة COGS (حساب قائمة دخل مرتبط بمركز التكلفة)
            $details[] = new JournalEntryDetailDto(
                account_id: $cogsAccountId,
                debit: $totalCost,
                credit: 0.0,
                cost_center_id: $costCenterId,
                description: "تكلفة البضاعة المباعة (COGS) - فاتورة رقم: {$invoice->invoice_number}"
            );

            // دائن: خروج البضاعة من أصل المخزون
            $details[] = new JournalEntryDetailDto(
                account_id: $inventoryAssetAccountId,
                debit: 0.0,
                credit: $totalCost,
                description: "صرف بضاعة مباعة من المخزون - فاتورة رقم: {$invoice->invoice_number}"
            );
        }

        if (empty($details)) {
            return null;
        }

        return DB::transaction(function () use ($invoice, $details, $currencyId): JournalEntry {
            $entryDto = new JournalEntryDto(
                date: $invoice->invoice_date?->format('Y-m-d') ?? now()->toDateString(),
                details: $details,
                description: "قيد إثبات فاتورة مبيعات رقم: {$invoice->invoice_number}",
                currency_id: $currencyId,
                source: EntrySource::Sales->value,
                reference_type: SalesInvoice::class,
                reference_id: (int) $invoice->id
            );

            $entry = $this->journalEntryService->createEntry($entryDto);

            return $this->journalEntryService->postEntry($entry);
        });
    }

    /**
     * حساب الأستاذ المرتبط بصندوق الدفعة أو بنكها، أو null إذا لم يُحدَّد لها صندوق ولا بنك.
     * الدفع بالنقاط يسدّد من التزام المنشأة بنقاط الأعضاء
     */
    public function paymentAccountId(SalesInvoicePayment|SalesReturnPayment $payment): ?int
    {
        if ($payment instanceof SalesInvoicePayment && $payment->payment_method === SaleLoyaltyService::POINTS_METHOD) {
            return $this->accountMappingService->getAccountId(LoyaltyInstaller::LIABILITY_KEY);
        }

        if ($payment->box_id) {
            return $payment->box?->account_id
                ? (int) $payment->box->account_id
                : throw new RuntimeException('الصندوق النقدي المحدد غير مربوط بحساب محاسبي في دليل الحسابات.');
        }

        if ($payment->bank_account_id) {
            return $payment->bankAccount?->account_id
                ? (int) $payment->bankAccount->account_id
                : throw new RuntimeException('الحساب البنكي المحدد غير مربوط بحساب محاسبي في دليل الحسابات.');
        }

        return null;
    }

    /**
     * $date يُمرَّر عند إعادة ترحيل فاتورة عُدّلت، ليبقى التحصيل في يومه ولا ينتقل إلى يوم التعديل
     */
    public function createInvoicePaymentJournalEntry(
        SalesInvoice $invoice,
        float $amount,
        int $paymentAccountId,
        ?string $referenceNumber = null,
        ?string $notes = null,
        ?string $date = null
    ): ?JournalEntry {
        $amount = round($amount, 4);
        if ($amount <= 0.0) {
            return null;
        }

        $invoice->loadMissing('partner');
        $currencyId = $this->resolveCurrencyId($invoice->currency_id ? (int) $invoice->currency_id : null);
        $receivableAccountId = $this->partnerAccountResolver->receivableAccountId($invoice->partner);
        $customerName = $invoice->partner?->name ?? 'العميل';

        $details = [
            // الطرف المدين: دخول النقدية بالصندوق أو الحساب البنكي
            new JournalEntryDetailDto(
                account_id: $paymentAccountId,
                debit: $amount,
                credit: 0.0,
                description: $notes ?: "تحصيل دفعة مبيعات - فاتورة رقم: {$invoice->invoice_number}" . ($referenceNumber ? " (مرجع: {$referenceNumber})" : '')
            ),
            // الطرف الدائن: تخفيض حساب العميل (الذمم المدينة)
            new JournalEntryDetailDto(
                account_id: $receivableAccountId,
                debit: 0.0,
                credit: $amount,
                description: $notes ?: "سداد وتحصيل من العميل ({$customerName}) - فاتورة رقم: {$invoice->invoice_number}",
                party_type: Partner::class,
                party_id: (string) $invoice->partner_id
            ),
        ];

        return DB::transaction(function () use ($invoice, $details, $referenceNumber, $currencyId, $date): JournalEntry {
            $entryDto = new JournalEntryDto(
                date: $date ?? now()->toDateString(),
                details: $details,
                description: "قيد تحصيل دفعة على فاتورة مبيعات رقم: {$invoice->invoice_number}" . ($referenceNumber ? " (مرجع: {$referenceNumber})" : ''),
                currency_id: $currencyId,
                source: EntrySource::Sales->value,
                reference_type: SalesInvoice::class,
                reference_id: (int) $invoice->id
            );

            $entry = $this->journalEntryService->createEntry($entryDto);

            return $this->journalEntryService->postEntry($entry);
        });
    }

    public function deleteInvoiceJournalEntries(SalesInvoice $invoice): void
    {
        $this->journalEntryService->deleteDocumentEntries(SalesInvoice::class, (int) $invoice->id);
    }

    public function createReturnJournalEntry(SalesReturn $return): ?JournalEntry
    {
        $return->loadMissing(['items.product', 'partner']);

        $costCenterId = $return->cost_center_id ? (int) $return->cost_center_id : null;
        $currencyId = $this->resolveCurrencyId($return->currency_id ? (int) $return->currency_id : null);

        $receivableAccountId = $this->partnerAccountResolver->receivableAccountId($return->partner);
        $returnSalesAccountId = $this->resolveAccountId('sales_returns', '4102');
        $taxVatOutputAccountId = $this->resolveAccountId('tax_vat_output', '21201');
        $discountAllowedAccountId = $this->resolveAccountId('sales_discount_allowed', '4103');
        $cogsAccountId = $this->resolveAccountId('sales_cogs', '5101');
        $inventoryAssetAccountId = $this->resolveAccountId('inventory_asset', '11301');

        $details = [];

        // 1. الطرف المدين: مردودات ومسموحات المبيعات (حساب قائمة دخل مرتبط بمركز التكلفة)
        $subtotal = round((float) $return->subtotal, 4);
        if ($subtotal > 0) {
            $details[] = new JournalEntryDetailDto(
                account_id: $returnSalesAccountId,
                debit: $subtotal,
                credit: 0.0,
                cost_center_id: $costCenterId,
                description: "إثبات مردودات مبيعات - إشعار دائن رقم: {$return->return_number}"
            );
        }

        // 2. الطرف المدين: عكس ضريبة القيمة المضافة للمخرجات
        $vatAmount = round((float) $return->vat_amount, 4);
        if ($vatAmount > 0) {
            $details[] = new JournalEntryDetailDto(
                account_id: $taxVatOutputAccountId,
                debit: $vatAmount,
                credit: 0.0,
                description: "عكس ضريبة مخرجات لمردود مبيعات رقم: {$return->return_number}"
            );
        }

        // 3. الطرف الدائن: عكس الخصم المسموح به الممنوح سابقاً إن وجد (حساب قائمة دخل مرتبط بمركز التكلفة)
        $discountAmount = round((float) $return->discount_amount, 4);
        if ($discountAmount > 0) {
            $details[] = new JournalEntryDetailDto(
                account_id: $discountAllowedAccountId,
                debit: 0.0,
                credit: $discountAmount,
                cost_center_id: $costCenterId,
                description: "عكس خصم مسموح به لمردود مبيعات رقم: {$return->return_number}"
            );
        }

        // 4. الطرف الدائن: تخفيض مستحقات العميل بإجمالي قيمة المردود
        $totalAmount = round((float) $return->total_amount, 4);
        if ($totalAmount > 0) {
            $customerName = $return->partner?->name ?? 'العميل';
            $details[] = new JournalEntryDetailDto(
                account_id: $receivableAccountId,
                debit: 0.0,
                credit: $totalAmount,
                description: "تخفيض مستحقات العميل ({$customerName}) بموجب مردود مبيعات رقم: {$return->return_number}",
                party_type: Partner::class,
                party_id: (string) $return->partner_id
            );
        }

        // 5. عكس قيد تكلفة البضاعة المباعة وإعادة تقييم المخزون للأصناف ذات الخصم المخزني السليمة فقط (item_condition = good)
        $totalCost = 0.0;
        foreach ($return->items as $item) {
            if ($item->kitchen_section_id !== null || ($item->product && $item->product->skipsStockTracking())) {
                continue;
            }
            if ($item->item_condition === 'good') {
                $totalCost += ((float) $item->cost_price * (float) $item->quantity);
            }
        }
        $totalCost = round($totalCost, 4);

        if ($totalCost > 0) {
            // مدين: إعادة إدخال البضاعة لأصل المخزون
            $details[] = new JournalEntryDetailDto(
                account_id: $inventoryAssetAccountId,
                debit: $totalCost,
                credit: 0.0,
                description: "إعادة إدخال بضاعة مرتجعة سليمة للمخزون - مردود رقم: {$return->return_number}"
            );

            // دائن: عكس تكلفة البضاعة المباعة COGS (حساب قائمة دخل مرتبط بمركز التكلفة)
            $details[] = new JournalEntryDetailDto(
                account_id: $cogsAccountId,
                debit: 0.0,
                credit: $totalCost,
                cost_center_id: $costCenterId,
                description: "عكس تكلفة بضاعة مباعة لمردود مبيعات رقم: {$return->return_number}"
            );
        }

        if (empty($details)) {
            return null;
        }

        return DB::transaction(function () use ($return, $details, $currencyId): JournalEntry {
            $entryDto = new JournalEntryDto(
                date: $return->return_date?->format('Y-m-d') ?? now()->toDateString(),
                details: $details,
                description: "قيد إثبات مردود مبيعات رقم: {$return->return_number}",
                currency_id: $currencyId,
                source: EntrySource::Sales->value,
                reference_type: SalesReturn::class,
                reference_id: (int) $return->id
            );

            $entry = $this->journalEntryService->createEntry($entryDto);

            return $this->journalEntryService->postEntry($entry);
        });
    }

    public function createReturnPaymentJournalEntry(
        SalesReturn $return,
        float $amount,
        int $paymentAccountId,
        ?string $referenceNumber = null,
        ?string $notes = null
    ): ?JournalEntry {
        $amount = round($amount, 4);
        if ($amount <= 0.0) {
            return null;
        }

        $return->loadMissing('partner');
        $currencyId = $this->resolveCurrencyId($return->currency_id ? (int) $return->currency_id : null);
        $receivableAccountId = $this->partnerAccountResolver->receivableAccountId($return->partner);
        $customerName = $return->partner?->name ?? 'العميل';

        $details = [
            // الطرف المدين: استعادة التزام الذمة المدينة للعميل بمبلغ الرد النقدي
            new JournalEntryDetailDto(
                account_id: $receivableAccountId,
                debit: $amount,
                credit: 0.0,
                description: $notes ?: "استرداد وصرف نقدي للعميل ({$customerName}) بموجب مردود رقم: {$return->return_number}",
                party_type: Partner::class,
                party_id: (string) $return->partner_id
            ),
            // الطرف الدائن: خروج السيولة من الخزينة أو البنك
            new JournalEntryDetailDto(
                account_id: $paymentAccountId,
                debit: 0.0,
                credit: $amount,
                description: $notes ?: "صرف مبلغ مردود مبيعات - إشعار رقم: {$return->return_number}" . ($referenceNumber ? " (مرجع: {$referenceNumber})" : '')
            ),
        ];

        return DB::transaction(function () use ($return, $details, $referenceNumber, $currencyId): JournalEntry {
            $entryDto = new JournalEntryDto(
                date: now()->toDateString(),
                details: $details,
                description: "قيد رد وصرف مبلغ مردود مبيعات رقم: {$return->return_number}" . ($referenceNumber ? " (مرجع: {$referenceNumber})" : ''),
                currency_id: $currencyId,
                source: EntrySource::Sales->value,
                reference_type: SalesReturn::class,
                reference_id: (int) $return->id
            );

            $entry = $this->journalEntryService->createEntry($entryDto);

            return $this->journalEntryService->postEntry($entry);
        });
    }

    public function deleteReturnJournalEntries(SalesReturn $return): void
    {
        $this->journalEntryService->deleteDocumentEntries(SalesReturn::class, (int) $return->id);
    }

    protected function resolveCurrencyId(?int $currencyId = null): int
    {
        if ($currencyId !== null && $currencyId > 0) {
            return $currencyId;
        }

        $defaultId = Currency::base()->value('id')
            ?? Currency::where('is_active', true)->orderBy('id')->value('id')
            ?? Currency::orderBy('id')->value('id');

        if (! $defaultId) {
            throw new RuntimeException('لا توجد عملة افتراضية معرّفة في النظام، يرجى تعريف العملة المحلية في جدول العملات أولاً.');
        }

        return (int) $defaultId;
    }

    protected function resolveAccountId(string $mappingKey, string $defaultCode): int
    {
        try {
            $accountId = $this->accountMappingService->getAccountId($mappingKey);
            if ($accountId) {
                return (int) $accountId;
            }
        } catch (Throwable) {
            // في حال عدم ضبط المفتاح في التوجيه المحاسبي، يتم الانتقال تلقائياً للكود الافتراضي في دليل الحسابات
        }

        $fallbackId = Account::where('code', $defaultCode)->value('id');
        if ($fallbackId) {
            return (int) $fallbackId;
        }

        throw new RuntimeException("تعذر العثور على الحساب المالي للمفتاح: [{$mappingKey}] أو الكود المحاسبي الافتراضي: [{$defaultCode}].");
    }
}