<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services\Pricing;

use App\Modules\Loyalty\Enums\OfferAudience;
use App\Modules\Loyalty\Models\Offer;
use App\Modules\Loyalty\Models\OfferUse;
use Illuminate\Database\Eloquent\Collection;

/**
 * أي العروض السارية يستحقها هذا العميل، ولماذا لا يستحق غيرها
 */
class OfferEligibility
{
    /**
     * @return Collection<int, Offer> كل العروض السارية في وقت البيع بأصنافها
     */
    public function running(SaleContext $context): Collection
    {
        return Offer::query()
            ->runningAt($context->at)
            ->with(['items.productUnit.unit', 'items.product', 'items.category', 'segments'])
            ->orderBy('id')
            ->get();
    }

    /**
     * سبب عدم استحقاق العرض، أو null إن استحقه.
     * $lock يقفل العرض المحدود قبل عدّ استخداماته، فلا يتجاوز جهازان الحد معاً
     */
    public function rejectionReason(Offer $offer, SaleContext $context, bool $lock = false): ?string
    {
        if ($offer->audience !== OfferAudience::Everyone && $context->segmentId === null) {
            return 'العرض للأعضاء فقط، والعميل غير مسجل.';
        }

        if ($offer->audience === OfferAudience::Segments && ! $offer->segments->contains('id', $context->segmentId)) {
            return "العرض لشريحة: {$offer->segments->pluck('name')->implode('، ')}.";
        }

        if ($offer->code !== null && ! $this->sameCode($offer->code, $context->offerCode)) {
            return 'العرض يحتاج كتابة الكود.';
        }

        return $offer->hasLimit() ? $this->limitReason($offer, $context, $lock) : null;
    }

    public function sameCode(string $code, ?string $entered): bool
    {
        return mb_strtolower(trim($code)) === mb_strtolower(trim((string) $entered));
    }

    protected function limitReason(Offer $offer, SaleContext $context, bool $lock): ?string
    {
        if ($lock) {
            Offer::query()->whereKey($offer->id)->lockForUpdate()->first(['id']);
        }

        $used = fn (?int $memberId): int => OfferUse::query()
            ->where('offer_id', $offer->id)
            ->when($context->invoiceId, fn ($q, int $id) => $q->where('sales_invoice_id', '!=', $id))
            ->when($memberId, fn ($q, int $id) => $q->where('member_id', $id))
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->count();

        if ($offer->max_uses !== null && $used(null) >= $offer->max_uses) {
            return 'انتهى العدد المتاح من العرض.';
        }

        if ($offer->max_per_member !== null && $context->memberId !== null && $used($context->memberId) >= $offer->max_per_member) {
            return 'استفاد العضو من العرض بالعدد المسموح له.';
        }

        return null;
    }
}
