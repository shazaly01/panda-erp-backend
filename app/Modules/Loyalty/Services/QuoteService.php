<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services;

use App\Modules\Loyalty\Enums\EarnBlock;
use App\Modules\Loyalty\Enums\OfferItemRole;
use App\Modules\Loyalty\Models\LoyaltyInvoice;
use App\Modules\Loyalty\Models\LoyaltySettings;
use App\Modules\Loyalty\Models\Member;
use App\Modules\Loyalty\Models\Offer;
use App\Modules\Loyalty\Services\Pricing\AppliedOffer;
use App\Modules\Loyalty\Services\Pricing\InvoiceMath;
use App\Modules\Loyalty\Services\Pricing\OfferEligibility;
use App\Modules\Loyalty\Services\Pricing\SalePricingService;
use App\Modules\Sales\Models\SalesInvoice;

/**
 * ما يراه الكاشير قبل التحصيل: العضو ونقاطه، وعروض السلة، ولماذا لا يشمله عرض، وكم يمكن دفعه بالنقاط. لا يحفظ شيئاً
 */
class QuoteService
{
    public function __construct(
        protected SaleLoyaltyService $sales,
        protected SalePricingService $pricing,
        protected OfferEligibility $eligibility,
        protected MemberService $members,
        protected MemberPresenter $presenter,
        protected PointsLedger $ledger,
        protected RedemptionService $redemption
    ) {}

    /**
     * @param array<string, mixed> $data سلة بنفس مفاتيح الفاتورة، ومعها points_amount المراد دفعه بالنقاط
     * @return array<string, mixed>
     */
    public function quote(array $data): array
    {
        $invoice = ! empty($data['invoice_id']) ? SalesInvoice::query()->findOrFail((int) $data['invoice_id']) : null;
        $partnerId = (int) ($data['partner_id'] ?? $invoice?->partner_id ?? 0);
        $member = $partnerId > 0 ? $this->members->activeForPartner($partnerId) : null;

        ['context' => $context, 'items' => $items, 'row' => $row] = $this->sales->quoteContext($data, $invoice, $member);
        $priced = $context !== null ? $this->pricing->apply($items, $context) : $this->pricing->untouched($items);
        $header = $invoice?->only(['discount_type', 'discount_value', 'service_charge', 'delivery_fee']) ?? [];
        $totals = InvoiceMath::totals(['items' => $priced['items']] + $data + $header);

        return [
            'member'      => $member !== null ? $this->presenter->card($member) : null,
            'items'       => array_map(fn (array $item): array => [
                'discount_type'      => $item['discount_type'] ?? 'fixed',
                'discount_value'     => (float) ($item['discount_value'] ?? 0),
                'loyalty_offer_id'   => $item['loyalty_offer_id'],
                'loyalty_offer_name' => $priced['offers'][$item['loyalty_offer_id']]->name ?? null,
            ], array_values($priced['items'])),
            'offers'      => array_map(fn (AppliedOffer $applied): array => [
                'id'     => $applied->offer->id,
                'name'   => $applied->offer->name,
                'type'   => $applied->offer->type->value,
                'times'  => $applied->times,
                'saving' => $applied->saving(),
            ], $priced['result']->applied),
            'suggestions' => array_map(fn (array $suggestion): array => $this->suggestion($suggestion['offer'], $suggestion['missing']), $priced['result']->suggestions),
            'excluded'    => array_map(fn (array $row): array => [
                'id' => $row['offer']->id, 'name' => $row['offer']->name, 'reason' => $row['reason'],
            ], $priced['excluded']),
            'code'        => $context?->offerCode !== null ? $this->codeResult($context->offerCode, $priced) : null,
            'totals'      => $totals,
            'points'      => $member !== null && $context !== null
                ? $this->points($member, $row, $totals, (float) ($data['points_amount'] ?? 0), (float) ($data['exchange_rate'] ?? $invoice?->exchange_rate ?? 1) ?: 1.0)
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function suggestion(Offer $offer, float $missing): array
    {
        $gift = $offer->itemsWithRole(OfferItemRole::Gift)->first();

        return [
            'offer_id'        => $offer->id,
            'offer_name'      => $offer->name,
            'product_id'      => $gift->product_id,
            'product_unit_id' => $gift->product_unit_id,
            'missing'         => $missing,
            'message'         => "للعميل هدية من عرض «{$offer->name}»: أضف {$missing} × {$gift->title()} إلى السلة.",
        ];
    }

    /**
     * @param array{offers: array<int, Offer>, excluded: list<array{offer: Offer, reason: string}>, result: \App\Modules\Loyalty\Services\Pricing\PricingResult, items: array<int, array<string, mixed>>} $priced
     * @return array{valid: bool, applied: bool, message: string}
     */
    protected function codeResult(string $code, array $priced): array
    {
        $offers = collect($priced['offers'])->filter(fn (Offer $offer): bool => $offer->code !== null && $this->eligibility->sameCode($offer->code, $code));

        if ($offers->isEmpty()) {
            return ['valid' => false, 'applied' => false, 'message' => 'الكود غير صحيح أو انتهى عرضه.'];
        }

        $applied = collect($priced['result']->applied)->first(fn (AppliedOffer $applied): bool => $offers->has($applied->offer->id));

        if ($applied !== null) {
            return ['valid' => true, 'applied' => true, 'message' => "طُبّق عرض «{$applied->offer->name}»."];
        }

        $excluded = collect($priced['excluded'])->first(fn (array $row): bool => $offers->has($row['offer']->id));

        return [
            'valid'   => $excluded === null,
            'applied' => false,
            'message' => $excluded['reason'] ?? 'الكود صحيح، لكن السلة لا تستوفي شرط عرضه أو أخذت عرضاً أوفر.',
        ];
    }

    /**
     * @param array{lines: float, tax: float, net: float, total: float} $totals
     * @param float $amount ما يريد العميل دفعه بالنقاط، بعملة الفاتورة
     * @return array<string, mixed>
     */
    protected function points(Member $member, ?LoyaltyInvoice $row, array $totals, float $amount, float $rate): array
    {
        $settings = LoyaltySettings::current();
        $row = $row?->member_id === $member->id ? $row : null;
        $pointValue = (float) ($row->point_value ?? $settings->point_value);
        $available = $this->ledger->balance($member->id) + (float) ($row?->points_redeemed ?? 0);
        $maximum = min(
            RedemptionService::maximumFor($settings, $totals['total']),
            floor(round($settings->worth($available, $pointValue) / $rate * 100, 4)) / 100
        );
        $minimum = ceil(round((float) $settings->min_redeem_points * $pointValue / $rate * 100, 4)) / 100;
        $new = round($amount - (float) ($row?->redeemed_amount ?? 0), 2);

        $blocked = match (true) {
            $row !== null => $row->earn_blocked === EarnBlock::Credit ? null : $row->earn_blocked,
            ! $settings->points_enabled => EarnBlock::Disabled,
            $this->sales->reachedDailyLimit($settings, $member->id, now()) => EarnBlock::DailyLimit,
            default => null,
        };

        return [
            // بافتراض سداد الفاتورة كاملة
            'will_earn'         => $blocked !== null ? 0.0 : SaleLoyaltyService::pointsFor(
                ($totals['net'] - $amount) * $rate,
                (float) ($row->earn_amount ?? $settings->earn_amount),
                (float) ($row->earn_points ?? $settings->earn_points),
                $row !== null ? (float) $row->multiplier : SaleLoyaltyService::multiplierOf($member)
            ),
            'earn_blocked'      => $blocked?->label(),
            'earns_on_credit'   => $settings->earn_on_credit,
            'point_value'       => $pointValue,
            'can_redeem'        => $maximum > 0 && $maximum >= $minimum,
            'min_amount'        => $minimum,
            'max_amount'        => $maximum,
            'points_needed'     => round($amount * $rate / $pointValue, 4),
            'approval_required' => $new > 0 && $this->redemption->needsApproval($settings, $new * $rate),
        ];
    }
}
