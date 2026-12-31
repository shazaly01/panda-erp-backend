<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services;

use App\Modules\Loyalty\Enums\PointMovementType;
use App\Modules\Loyalty\Models\LoyaltySettings;
use App\Modules\Loyalty\Models\Member;
use App\Modules\Loyalty\Models\PointMovement;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الكاتب الوحيد لحركات النقاط. الرصيد هو مجموع الحركات دائماً، ولا يُخزَّن في مكان آخر فيختلف عنها
 */
class PointsLedger
{
    public const EPSILON = 0.00005;

    /** ما دخل الرصيد: كسب الفواتير بعد تصحيحاته، والتسويات بالزيادة */
    private const INCOMING = "(type = 'earn' OR (type = 'adjust' AND points > 0))";

    /**
     * قفل أصحاب النقاط قبل قراءة رصيدهم، بترتيب ثابت حتى لا يتعارض جهازان
     *
     * @param array<int, int|null> $memberIds
     */
    public function lock(array $memberIds): void
    {
        $ids = array_values(array_unique(array_filter($memberIds)));

        if ($ids !== []) {
            Member::withTrashed()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    /**
     * $current يقرأ آخر رصيد محفوظ لا رصيد بداية المعاملة، ويُستخدم بعد القفل
     */
    public function balance(int $memberId, bool $current = false): float
    {
        return round((float) PointMovement::query()
            ->where('member_id', $memberId)
            ->when($current, fn (Builder $q) => $q->lockForUpdate())
            ->sum('points'), 4);
    }

    /**
     * @param array{sales_invoice_id?: int|null, reason?: string|null, happened_at?: CarbonInterface|null, created_by?: int|null} $details
     */
    public function record(int $memberId, PointMovementType $type, float $points, array $details = []): void
    {
        $points = round($points, 4);

        if (abs($points) < self::EPSILON) {
            return;
        }

        PointMovement::create([
            'member_id'   => $memberId,
            'type'        => $type,
            'points'      => $points,
            'happened_at' => $details['happened_at'] ?? now(),
        ] + $details);
    }

    /**
     * تسوية يدوية بسبب. الخصم لا يتجاوز الرصيد
     */
    public function adjust(Member $member, float $points, string $reason, int $userId): void
    {
        DB::transaction(function () use ($member, $points, $reason, $userId): void {
            $this->lock([$member->id]);

            if ($points < 0 && $this->balance($member->id, true) + $points < -self::EPSILON) {
                throw ValidationException::withMessages(['points' => ['الخصم أكبر من رصيد العضو.']]);
            }

            $this->record($member->id, PointMovementType::Adjust, $points, ['reason' => $reason, 'created_by' => $userId]);
        });
    }

    /**
     * نقاط ستنتهي خلال أيام إن لم تُصرف
     */
    public function expiringWithin(int $memberId, int $days = 30): float
    {
        $cutoff = $this->expiryCutoff();

        if ($cutoff === null) {
            return 0.0;
        }

        return round(max(0.0, (float) $this->expirable($cutoff->addDays($days))->where('member_id', $memberId)->value('due')), 4);
    }

    /**
     * مجموع ما سينتهي خلال أيام عند كل الأعضاء
     */
    public function totalExpiringWithin(int $days): float
    {
        $cutoff = $this->expiryCutoff();

        if ($cutoff === null) {
            return 0.0;
        }

        $due = $this->expirable($cutoff->addDays($days))->groupBy('member_id');

        return round((float) DB::query()->fromSub($due, 'dues')->where('due', '>', 0)->sum('due'), 4);
    }

    /**
     * إنهاء النقاط التي مضت مدتها دون صرف. الأقدم يُصرف أولاً، فلا ينتهي إلا ما لم تغطّه المصروفات
     *
     * @return int عدد الأعضاء الذين انتهت لهم نقاط
     */
    public function expireDue(): int
    {
        $cutoff = $this->expiryCutoff();

        if ($cutoff === null) {
            return 0;
        }

        $memberIds = $this->expirable($cutoff)->addSelect('member_id')->groupBy('member_id')->having('due', '>', self::EPSILON)->pluck('member_id');

        foreach ($memberIds as $memberId) {
            DB::transaction(function () use ($memberId, $cutoff): void {
                $this->lock([(int) $memberId]);
                $due = (float) $this->expirable($cutoff)->where('member_id', $memberId)->lockForUpdate()->value('due');

                $this->record((int) $memberId, PointMovementType::Expire, -max(0.0, $due));
            });
        }

        return $memberIds->count();
    }

    protected function expiryCutoff(): ?CarbonInterface
    {
        $months = LoyaltySettings::current()->expiry_months;

        return $months === null ? null : now()->startOfDay()->subMonthsNoOverflow($months);
    }

    /**
     * المستحق انتهاؤه = ما دخل قبل التاريخ − كل ما خرج
     */
    protected function expirable(CarbonInterface $cutoff): Builder
    {
        return PointMovement::query()->selectRaw(
            'SUM(CASE WHEN ' . self::INCOMING . ' THEN (CASE WHEN happened_at < ? THEN points ELSE 0 END) ELSE points END) as due',
            [$cutoff->toDateTimeString()]
        );
    }
}
