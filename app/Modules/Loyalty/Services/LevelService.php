<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services;

use App\Modules\Loyalty\Enums\LevelBasis;
use App\Modules\Loyalty\Models\Level;
use App\Modules\Loyalty\Models\LoyaltyInvoice;
use App\Modules\Loyalty\Models\LoyaltySettings;
use App\Modules\Loyalty\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * مستوى العضو من مشترياته أو زياراته خلال المدة المحددة.
 * الترقية فور البيع حتى يفرح بها العميل وقتها، والتخفيض في المراجعة اليومية فقط
 */
class LevelService
{
    /**
     * المستوى المستحق لإنجاز معيّن، أو null إن لم يبلغ أدنى مستوى
     */
    public function levelFor(float $progress): ?Level
    {
        return $this->activeLevels()->last(fn (Level $level): bool => (float) $level->threshold <= $progress);
    }

    public function upgrade(Member $member): void
    {
        $target = $this->levelFor($this->progress($member));
        $current = $member->level;

        if ($target === null || $target->id === $member->level_id) {
            return;
        }

        if ($current === null || ! $current->is_active || $current->trashed() || (float) $target->threshold > (float) $current->threshold) {
            $member->update(['level_id' => $target->id]);
            $member->setRelation('level', $target);
        }
    }

    /**
     * مراجعة مستويات كل الأعضاء صعوداً ونزولاً: يومياً، وبعد تغيير المستويات أو أساسها
     *
     * @return int عدد من تغيّر مستواهم
     */
    public function refreshAll(): int
    {
        $progress = $this->invoices(LoyaltySettings::current())
            ->groupBy('member_id')
            ->selectRaw('member_id, ' . $this->measure() . ' as progress')
            ->pluck('progress', 'member_id');

        $changes = [];
        foreach (Member::query()->select(['id', 'level_id'])->lazyById(1000) as $member) {
            $levelId = $this->levelFor((float) ($progress[$member->id] ?? 0))?->id;

            if ($levelId !== $member->level_id) {
                $changes[$levelId ?? 0][] = $member->id;
            }
        }

        foreach ($changes as $levelId => $memberIds) {
            foreach (array_chunk($memberIds, 1000) as $ids) {
                Member::query()->whereIn('id', $ids)->update(['level_id' => $levelId ?: null]);
            }
        }

        return array_sum(array_map('count', $changes));
    }

    public function progress(Member $member): float
    {
        return (float) $this->invoices(LoyaltySettings::current())
            ->where('member_id', $member->id)
            ->selectRaw($this->measure() . ' as progress')
            ->value('progress');
    }

    /**
     * المستوى التالي وما بقي للوصول إليه، ليشجّع الكاشير العميل
     *
     * @return array{name: string, remaining: float, basis: string}|null
     */
    public function next(Member $member): ?array
    {
        $progress = $this->progress($member);
        $next = $this->activeLevels()->first(fn (Level $level): bool => (float) $level->threshold > $progress);

        return $next === null ? null : [
            'name'      => $next->name,
            'remaining' => round((float) $next->threshold - $progress, 2),
            'basis'     => LoyaltySettings::current()->level_basis->value,
        ];
    }

    /**
     * @return Collection<int, Level> من الأدنى إلى الأعلى
     */
    protected function activeLevels(): Collection
    {
        // ذاكرة قصيرة داخل المراجعة الجماعية تكفيها قراءة واحدة
        return once(fn (): Collection => Level::query()->where('is_active', true)->orderBy('threshold')->orderBy('id')->get());
    }

    protected function invoices(LoyaltySettings $settings): Builder
    {
        return LoyaltyInvoice::query()
            ->whereNotNull('member_id')
            ->whereNull('voided_at')
            ->when($settings->level_period_months, fn (Builder $q, int $months) => $q->where('sold_at', '>=', now()->subMonths($months)));
    }

    /**
     * الزيارة يوم شراء لا فاتورة، حتى لا ترتفع بتقسيم المشتريات على فواتير
     */
    protected function measure(): string
    {
        return LoyaltySettings::current()->level_basis === LevelBasis::Visits
            ? 'COUNT(DISTINCT DATE(sold_at))'
            : 'COALESCE(SUM(net_amount), 0)';
    }
}
