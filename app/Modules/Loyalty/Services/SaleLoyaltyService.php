<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services;

use App\Modules\Loyalty\Enums\EarnBlock;
use App\Modules\Loyalty\Enums\OfferType;
use App\Modules\Loyalty\Enums\PointMovementType;
use App\Modules\Loyalty\Models\LoyaltyInvoice;
use App\Modules\Loyalty\Models\LoyaltySettings;
use App\Modules\Loyalty\Models\Member;
use App\Modules\Loyalty\Models\Offer;
use App\Modules\Loyalty\Models\OfferUse;
use App\Modules\Loyalty\Services\Pricing\InvoiceMath;
use App\Modules\Loyalty\Services\Pricing\SaleContext;
use App\Modules\Loyalty\Services\Pricing\SalePricingService;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesInvoiceItem;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * الجسر الوحيد بين فاتورة المبيعات والولاء.
 *
 * العروض والنقاط لفواتير نقطة البيع لحظة التحصيل فقط: السلة المعلّقة والطاولة المفتوحة تُحفظان بالسعر الأصلي،
 * فلا يعلق فيهما عرض انتهى. وبعد التحصيل تُطابَق النقاط بالفرق عند كل تعديل، بنسب وقت البيع.
 */
class SaleLoyaltyService
{
    public const POINTS_METHOD = 'points';

    public function __construct(
        protected MemberService $members,
        protected SalePricingService $pricing,
        protected PointsLedger $ledger,
        protected RedemptionService $redemption,
        protected LevelService $levels
    ) {}

    /**
     * بيانات فاتورة جديدة بعد حساب عروضها
     */
    public function prepareNew(array $data, int $partnerId): array
    {
        if (! $this->isCollecting($data, $data['channel'] ?? 'standard')) {
            $this->rejectPoints($data);

            return $this->atOriginalPrices($data);
        }

        return $this->withOffers($data, $this->contextNow($partnerId, $data['offer_code'] ?? null));
    }

    /**
     * بيانات تعديل فاتورة أو تحصيلها بعد حساب عروضها
     */
    public function prepareUpdate(SalesInvoice $invoice, array $data, bool $wasPosted): array
    {
        if ($wasPosted) {
            return $this->prepareEdit($invoice, $data);
        }

        if (! $this->isCollecting($data, $data['channel'] ?? $invoice->channel)) {
            $this->rejectPoints($data);

            return $this->atOriginalPrices($data);
        }

        // التحصيل قد يأتي بلا بنود: نقرأها ليُحفظ عليها خصم العروض
        $data['items'] ??= $this->itemsOf($invoice);
        $context = $this->contextNow((int) ($data['partner_id'] ?? $invoice->partner_id), $data['offer_code'] ?? null);

        return $this->withOffers($data, $context, $this->headerOf($invoice));
    }

    /**
     * سياق معاينة الكاشير: فاتورة جديدة، أو فاتورة سابقة تُعدّل فتُحسب بوقت بيعها.
     * ما بيع بلا ولاء يُحفظ تعديله بلا ولاء، فسياقه فارغ
     *
     * @return array{context: SaleContext|null, items: array<int, array<string, mixed>>, row: LoyaltyInvoice|null}
     */
    public function quoteContext(array $data, ?SalesInvoice $invoice, ?Member $member): array
    {
        if ($invoice?->posting_status !== 'posted') {
            return ['context' => new SaleContext(now(), $member?->id, $member?->segment_id, $data['offer_code'] ?? null), 'items' => $data['items'], 'row' => null];
        }

        $row = $this->rowOf($invoice);

        return $row !== null
            ? ['context' => $this->contextOf($row, $data['offer_code'] ?? null), 'items' => $this->flagSavedOffers($invoice, $data['items']), 'row' => $row]
            : ['context' => null, 'items' => $data['items'], 'row' => null];
    }

    /**
     * فاتورة مرحّلة بيعت بالولاء: تعديلها يُحسب بعروض وقتها ولو أُغلق الموديول بعدها
     */
    public function wasSoldWithLoyalty(int $invoiceId): bool
    {
        return LoyaltyInvoice::query()
            ->where('sales_invoice_id', $invoiceId)
            ->whereNull('voided_at')
            ->whereIn('sales_invoice_id', SalesInvoice::query()->whereKey($invoiceId)->where('posting_status', 'posted')->select('id'))
            ->exists();
    }

    /**
     * تسجيل أثر الفاتورة على العضو عند ترحيلها: استخدام العروض، والدفع بالنقاط، والكسب.
     * إعادة الترحيل بعد تعديل تسجل الفرق فقط
     *
     * @param CarbonInterface|null $originallyPostedAt وقت الترحيل الأول عند تعديل فاتورة مرحّلة
     * @param array<string, mixed> $input ما أرسله الكاشير: كود العرض وموافقة المشرف
     */
    public function settle(SalesInvoice $invoice, int $userId, ?CarbonInterface $originallyPostedAt = null, array $input = []): void
    {
        $row = $this->rowOf($invoice);
        $isNewSale = $row === null && $originallyPostedAt === null;

        if ($row === null && (! config('loyalty.enabled') || $invoice->channel !== 'pos' || ! $isNewSale)) {
            $this->rejectUntrackedPoints($invoice);

            if ($isNewSale) {
                $this->markStandardPurchase($invoice);
            }

            return;
        }

        $member = $this->memberOf($invoice, $row);
        $this->ledger->lock([$member?->id, $row?->member_id]);

        $row ??= $this->open($invoice, $member, $userId, $input['offer_code'] ?? null);

        if ($row->member_id !== $member?->id) {
            $this->moveToMember($row, $member, $userId);
        }

        $this->syncUses($invoice, $row);
        $this->syncRedemption($invoice, $row, $member, $this->approvalToken($input), $userId);
        $this->syncEarning($invoice, $row, $member, $userId);
        $row->save();

        if ($member !== null) {
            $this->members->markPurchase($member, $row->sold_at);
            $this->levels->upgrade($member);
        }
    }

    /**
     * إلغاء الفاتورة أو حذفها: تعود النقاط المصروفة وتُسحب المكتسبة، ولو صار الرصيد سالباً
     */
    public function release(SalesInvoice $invoice, ?int $userId): void
    {
        $row = $this->rowOf($invoice);

        if ($row === null) {
            $member = $invoice->posting_status === 'posted'
                ? Member::query()->where('partner_id', $invoice->partner_id)->whereNotNull('first_purchase_at')->first()
                : null;

            if ($member !== null) {
                $this->members->refreshFirstPurchase($member, $invoice->id);
            }

            return;
        }

        $this->ledger->lock([$row->member_id]);

        if ($row->member !== null) {
            $details = ['sales_invoice_id' => $invoice->id, 'reason' => 'إلغاء الفاتورة', 'happened_at' => $row->sold_at, 'created_by' => $userId];
            $this->ledger->record($row->member_id, PointMovementType::Earn, -(float) $row->points_earned, $details);
            $this->ledger->record($row->member_id, PointMovementType::Redeem, (float) $row->points_redeemed, $details);
            $this->members->refreshFirstPurchase($row->member, $invoice->id);
        }

        OfferUse::query()->where('sales_invoice_id', $invoice->id)->delete();
        $row->update(['points_earned' => 0, 'points_redeemed' => 0, 'redeemed_amount' => 0, 'voided_at' => now()]);
    }

    /**
     * النقاط المستحقة عن صافي مشتريات بنسب محفوظة، بلا تقريب إلى عدد صحيح حتى لا تضيع كسور الفواتير الصغيرة
     */
    public static function pointsFor(float $base, float $earnAmount, float $earnPoints, float $multiplier): float
    {
        return $earnAmount > 0 ? round(max(0.0, $base) / $earnAmount * $earnPoints * $multiplier, 4) : 0.0;
    }

    public static function multiplierOf(?Member $member): float
    {
        $level = $member?->level;

        return $level !== null && $level->is_active && ! $level->trashed() ? (float) $level->multiplier : 1.0;
    }

    /**
     * $current يقرأ آخر ما حُفظ لا ما كان في بداية المعاملة، ويُستخدم بعد قفل العضو
     */
    public function reachedDailyLimit(LoyaltySettings $settings, int $memberId, CarbonInterface $day, ?int $exceptInvoiceId = null, bool $current = false): bool
    {
        return $settings->daily_earning_invoices !== null && LoyaltyInvoice::query()
            ->where('member_id', $memberId)
            ->whereNull('voided_at')
            ->where('points_earned', '>', 0)
            ->whereDate('sold_at', $day->toDateString())
            ->when($exceptInvoiceId, fn ($q, int $id) => $q->where('sales_invoice_id', '!=', $id))
            ->when($current, fn ($q) => $q->lockForUpdate())
            ->count() >= $settings->daily_earning_invoices;
    }

    protected function isCollecting(array $data, ?string $channel): bool
    {
        return config('loyalty.enabled') && $channel === 'pos' && ! empty($data['auto_post']);
    }

    /**
     * تعديل فاتورة مرحّلة: ما بيع بلا ولاء يبقى بلا ولاء، وما بيع به يُعاد حسابه بعروض وقته
     */
    protected function prepareEdit(SalesInvoice $invoice, array $data): array
    {
        if (! isset($data['items'])) {
            return $data;
        }

        $row = $this->rowOf($invoice);

        if ($row === null) {
            return $this->atOriginalPrices($data);
        }

        $data['items'] = $this->flagSavedOffers($invoice, $data['items']);

        return $this->withOffers($data, $this->contextOf($row, $data['offer_code'] ?? null), $this->headerOf($invoice));
    }

    /**
     * خصم السطر المحفوظ من عرض ولم يغيّره المستخدم يُعاد حسابه. وما كتب له المستخدم خصماً آخر صار خصماً يدوياً
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    protected function flagSavedOffers(SalesInvoice $invoice, array $items): array
    {
        $saved = $invoice->items()->get()->keyBy('id');

        return array_map(function (array $item) use ($saved): array {
            /** @var SalesInvoiceItem|null $line */
            $line = ! empty($item['id']) ? $saved->get((int) $item['id']) : null;

            if ($line !== null && $line->loyalty_offer_id !== null && ($item['discount_type'] ?? 'fixed') === $line->discount_type
                && abs((float) ($item['discount_value'] ?? 0) - (float) $line->discount_value) < 0.005) {
                $item['loyalty_offer_id'] = $line->loyalty_offer_id;
            }

            return $item;
        }, $items);
    }

    /**
     * الإجمالي المحسوب بعروض الخادم يجب أن يطابق ما رآه الكاشير وقاله للعميل، وإلا يعيد الحساب
     *
     * @param array<string, mixed> $header خصم الفاتورة ورسومها المحفوظة إن لم تُرسل
     */
    protected function withOffers(array $data, SaleContext $context, array $header = []): array
    {
        $shown = InvoiceMath::totals($data + $header);
        $data['items'] = $this->pricing->apply($data['items'], $context, true)['items'];
        $actual = InvoiceMath::totals($data + $header);

        if (abs($shown['lines'] - $actual['lines']) > 0.009 || abs($shown['tax'] - $actual['tax']) > 0.009) {
            throw ValidationException::withMessages([
                'loyalty_quote' => ["تغيّرت العروض المطبقة: الإجمالي {$actual['total']} وليس {$shown['total']}. أعد حساب الفاتورة ثم أكمل."],
            ]);
        }

        return $data;
    }

    protected function atOriginalPrices(array $data): array
    {
        if (isset($data['items'])) {
            $data['items'] = $this->pricing->withoutOffers($data['items']);
        }

        return $data;
    }

    protected function contextNow(int $partnerId, ?string $offerCode): SaleContext
    {
        $member = $this->members->activeForPartner($partnerId);

        return new SaleContext(now(), $member?->id, $member?->segment_id, $offerCode);
    }

    protected function contextOf(LoyaltyInvoice $row, ?string $offerCode): SaleContext
    {
        return new SaleContext($row->sold_at, $row->member_id, $row->segment_id, $offerCode ?? $row->offer_code, $row->sales_invoice_id);
    }

    protected function rowOf(SalesInvoice $invoice): ?LoyaltyInvoice
    {
        return LoyaltyInvoice::query()->with('member')->where('sales_invoice_id', $invoice->id)->whereNull('voided_at')->first();
    }

    /**
     * العضو صاحب الفاتورة. إيقاف عضويته بعد البيع لا ينزع عنه فاتورته السابقة
     */
    protected function memberOf(SalesInvoice $invoice, ?LoyaltyInvoice $row): ?Member
    {
        return $row?->member !== null && $row->member->partner_id === (int) $invoice->partner_id
            ? $row->member
            : $this->members->activeForPartner((int) $invoice->partner_id);
    }

    protected function open(SalesInvoice $invoice, ?Member $member, int $userId, ?string $offerCode): LoyaltyInvoice
    {
        $settings = LoyaltySettings::current();
        $soldAt = now();

        $row = new LoyaltyInvoice([
            'sales_invoice_id' => $invoice->id,
            'member_id'        => $member?->id,
            'segment_id'       => $member?->segment_id,
            'level_id'         => $member?->level_id,
            'multiplier'       => self::multiplierOf($member),
            'earn_amount'      => $settings->earn_amount,
            'earn_points'      => $settings->earn_points,
            'point_value'      => $settings->point_value,
            'offer_code'       => $offerCode,
            'cashier_id'       => $userId,
            'sold_at'          => $soldAt,
            'points_earned'    => 0,
            'points_redeemed'  => 0,
            'redeemed_amount'  => 0,
        ]);
        $row->earn_blocked = $this->lastingBlock($settings, $member, $soldAt, $invoice->id);

        return $row;
    }

    /**
     * ما يمنع الكسب وقت البيع ويبقى مانعاً عند تعديل الفاتورة
     */
    protected function lastingBlock(LoyaltySettings $settings, ?Member $member, CarbonInterface $soldAt, int $invoiceId): ?EarnBlock
    {
        return match (true) {
            ! $settings->points_enabled => EarnBlock::Disabled,
            $member !== null && $this->reachedDailyLimit($settings, $member->id, $soldAt, $invoiceId, true) => EarnBlock::DailyLimit,
            default => null,
        };
    }

    /**
     * تصحيح عميل الفاتورة بعد بيعها: نقاطها تنتقل إلى العميل الصحيح، وأسعارها تبقى كما اتُّفق عليها
     */
    protected function moveToMember(LoyaltyInvoice $row, ?Member $member, int $userId): void
    {
        if ((float) $row->points_redeemed > 0) {
            throw ValidationException::withMessages(['partner_id' => ['دُفع جزء من الفاتورة بنقاط العميل، فلا يُغيَّر عميلها. ألغِها وسجّلها من جديد.']]);
        }

        if ($row->member !== null) {
            $this->ledger->record($row->member_id, PointMovementType::Earn, -(float) $row->points_earned, [
                'sales_invoice_id' => $row->sales_invoice_id, 'reason' => 'تغيير عميل الفاتورة', 'happened_at' => $row->sold_at, 'created_by' => $userId,
            ]);
            $this->members->refreshFirstPurchase($row->member, $row->sales_invoice_id);
        }

        $row->fill([
            'member_id'     => $member?->id,
            'level_id'      => $member?->level_id,
            'multiplier'    => self::multiplierOf($member),
            'points_earned' => 0,
        ]);
        $row->setRelation('member', $member);

        if ($row->earn_blocked !== EarnBlock::Disabled) {
            $row->earn_blocked = $this->lastingBlock(LoyaltySettings::current(), $member, $row->sold_at, $row->sales_invoice_id);
        }
    }

    protected function syncRedemption(SalesInvoice $invoice, LoyaltyInvoice $row, ?Member $member, ?string $token, int $userId): void
    {
        $amount = $this->paidByPoints($invoice);
        $increase = round($amount - (float) $row->redeemed_amount, 2);

        if (abs($increase) < 0.01) {
            return;
        }

        $points = round($amount * $this->rate($invoice) / (float) $row->point_value, 4);
        $newPoints = round($points - (float) $row->points_redeemed, 4);

        if ($increase > 0) {
            if ($member === null) {
                throw ValidationException::withMessages(['payments' => ['الدفع بالنقاط لأعضاء برنامج الولاء فقط.']]);
            }

            $this->redemption->authorize($invoice, $row, $member, $amount, $points, $token, $userId);
        }

        $this->ledger->record($row->member_id, PointMovementType::Redeem, -$newPoints, [
            'sales_invoice_id' => $invoice->id, 'happened_at' => $row->sold_at, 'created_by' => $userId,
        ]);
        $row->fill(['points_redeemed' => $points, 'redeemed_amount' => $amount]);
    }

    /**
     * الكسب على صافي البضاعة بعد الخصومات، دون ضريبة وتوصيل وخدمة، ودون ما دُفع بالنقاط نفسها
     */
    protected function syncEarning(SalesInvoice $invoice, LoyaltyInvoice $row, ?Member $member, int $userId): void
    {
        $net = round((float) $invoice->taxable_amount * $this->rate($invoice), 2);
        $base = $net - (float) $row->redeemed_amount * $this->rate($invoice);

        if ($row->earn_blocked === null || $row->earn_blocked === EarnBlock::Credit) {
            $row->earn_blocked = $base > 0 && $invoice->payment_status !== 'paid' && ! LoyaltySettings::current()->earn_on_credit
                ? EarnBlock::Credit
                : null;
        }

        $points = $member === null || $row->earn_blocked !== null
            ? 0.0
            : self::pointsFor($base, (float) $row->earn_amount, (float) $row->earn_points, (float) $row->multiplier);

        if ($member !== null) {
            $this->ledger->record($member->id, PointMovementType::Earn, $points - (float) $row->points_earned, [
                'sales_invoice_id' => $invoice->id, 'happened_at' => $row->sold_at, 'created_by' => $userId,
            ]);
        }

        $row->fill(['net_amount' => $net, 'points_earned' => $points]);
    }

    /**
     * سجل استخدام العروض من بنود الفاتورة المحفوظة
     */
    protected function syncUses(SalesInvoice $invoice, LoyaltyInvoice $row): void
    {
        // مجموعة عادية: مفاتيحها أرقام السطور كما يعرفها محرك العروض، لا أرقام السجلات
        $items = $invoice->items()->get()->toBase()->values();
        $offerIds = $items->pluck('loyalty_offer_id')->filter()->unique();
        $offers = Offer::withTrashed()->with(['items.productUnit'])->whereIn('id', $offerIds)->get();

        OfferUse::query()->where('sales_invoice_id', $invoice->id)->whereNotIn('offer_id', $offerIds)->delete();

        foreach ($offers as $offer) {
            $own = $items->where('loyalty_offer_id', $offer->id);
            $touched = $own;
            $times = 1;

            if ($offer->type === OfferType::Gift) {
                $open = $items->filter(fn (SalesInvoiceItem $item): bool => $item->loyalty_offer_id === $offer->id
                    || ($item->loyalty_offer_id === null && (float) $item->discount_amount <= 0));
                $usage = $this->pricing->usage($offer, $open->map(fn (SalesInvoiceItem $item): array => $item->only(['product_id', 'unit_id', 'quantity', 'unit_price']))->all());
                $touched = $items->only($usage['lines'] ?: $own->keys()->all());
                $times = $usage['times'];
            }

            OfferUse::query()->updateOrCreate(
                ['offer_id' => $offer->id, 'sales_invoice_id' => $invoice->id],
                [
                    'member_id'       => $row->member_id,
                    'segment_id'      => $row->segment_id,
                    'times'           => $times,
                    'discount_amount' => round((float) $own->sum('discount_amount') * $this->rate($invoice), 2),
                    'sales_amount'    => round((float) $touched->sum('subtotal') * $this->rate($invoice), 2),
                    'cost_amount'     => round($touched->sum(fn (SalesInvoiceItem $item): float => (float) $item->cost_price * (float) $item->quantity), 2),
                    'used_at'         => $row->sold_at,
                ]
            );
        }
    }

    /**
     * من اشترى بفاتورة عادية صار عميلاً فعلياً، وإن كانت نقاط الولاء لنقطة البيع وحدها
     */
    protected function markStandardPurchase(SalesInvoice $invoice): void
    {
        if (! config('loyalty.enabled')) {
            return;
        }

        $member = $this->members->activeForPartner((int) $invoice->partner_id);

        if ($member !== null) {
            $this->members->markPurchase($member, $invoice->invoice_date);
        }
    }

    protected function rejectPoints(array $data): void
    {
        foreach ($data['payments'] ?? [] as $payment) {
            if (($payment['payment_method'] ?? null) === self::POINTS_METHOD) {
                throw ValidationException::withMessages(['payments' => ['الدفع بالنقاط من نقطة البيع عند تحصيل الفاتورة فقط.']]);
            }
        }
    }

    protected function rejectUntrackedPoints(SalesInvoice $invoice): void
    {
        if ($this->paidByPoints($invoice) > 0) {
            throw ValidationException::withMessages(['payments' => ['الدفع بالنقاط من نقطة البيع عند تحصيل الفاتورة فقط.']]);
        }
    }

    protected function paidByPoints(SalesInvoice $invoice): float
    {
        return round((float) $invoice->payments()->where('payment_method', self::POINTS_METHOD)->sum('amount'), 2);
    }

    protected function approvalToken(array $input): ?string
    {
        foreach ($input['payments'] ?? [] as $payment) {
            if (($payment['payment_method'] ?? null) === self::POINTS_METHOD && ! empty($payment['approval_token'])) {
                return (string) $payment['approval_token'];
            }
        }

        return null;
    }

    protected function rate(SalesInvoice $invoice): float
    {
        return (float) $invoice->exchange_rate ?: 1.0;
    }

    /**
     * @return array<string, mixed>
     */
    protected function headerOf(SalesInvoice $invoice): array
    {
        return $invoice->only(['discount_type', 'discount_value', 'service_charge', 'delivery_fee']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function itemsOf(SalesInvoice $invoice): array
    {
        return $invoice->items()->get()->map(fn (SalesInvoiceItem $item): array => $item->only([
            'id', 'product_id', 'unit_id', 'quantity', 'unit_price', 'discount_type', 'discount_value', 'tax_rate', 'options', 'notes',
        ]))->all();
    }
}
