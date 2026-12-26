<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Services;

use App\Modules\Core\Services\SequenceService;
use App\Modules\Shareholding\Enums\MemberStatus;
use App\Modules\Shareholding\Enums\MovementType;
use App\Modules\Shareholding\Enums\SubscriptionStatus;
use App\Modules\Shareholding\Models\Member;
use App\Modules\Shareholding\Models\MemberRequest;
use App\Modules\Shareholding\Models\ShareCertificate;
use App\Modules\Shareholding\Models\ShareMovement;
use App\Modules\Shareholding\Models\ShareSubscription;
use App\Modules\Shareholding\Models\ShareTerms;
use App\Modules\Shareholding\Models\SurplusDistribution;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * المصدر الوحيد لحركات الأسهم وشهاداتها: كل زيادة أو نقص في أسهم عضو تمر من هنا
 */
class ShareLedgerService
{
    public function __construct(
        protected SequenceService $sequences
    ) {}

    /**
     * الشهر الناقص لا يُحتسب: السهم يدخل الأرباح من أول شهر كامل
     */
    public function countsFrom(string $effectiveDate): string
    {
        $date = CarbonImmutable::parse($effectiveDate);

        return ($date->day === 1 ? $date : $date->addMonthNoOverflow()->startOfMonth())->toDateString();
    }

    /**
     * آخر يوم في آخر سنة اعتُمد توزيعها: لا تتغير حركات الأسهم حتى هذا اليوم
     */
    public function lockedUntil(): ?string
    {
        $date = SurplusDistribution::query()
            ->approved()
            ->join('fiscal_years', 'fiscal_years.id', '=', 'shr_distributions.fiscal_year_id')
            ->max('fiscal_years.end_date');

        return $date ? substr((string) $date, 0, 10) : null;
    }

    public function assertDateIsOpen(string $date): void
    {
        $lockedUntil = $this->lockedUntil();

        if ($lockedUntil !== null && $date <= $lockedUntil) {
            throw ValidationException::withMessages([
                'date' => ["لا يمكن تغيير حركة الأسهم بتاريخ {$date} لأن أرباح الفترة حتى {$lockedUntil} وُزّعت واعتُمدت."],
            ]);
        }
    }

    /**
     * إثبات أسهم جديدة للعضو (شراء أو رصيد افتتاحي) وإصدار شهادتها بأرقام جديدة
     */
    public function issue(ShareSubscription $subscription, MovementType $type, int $shares, string $date, ?int $voucherId): ShareMovement
    {
        $this->assertDateIsOpen($date);

        $movement = ShareMovement::create([
            'member_id'       => $subscription->member_id,
            'type'            => $type,
            'shares'          => $shares,
            'unit_value'      => $subscription->share_value,
            'effective_date'  => $date,
            'counts_from'     => $this->countsFrom($date),
            'subscription_id' => $subscription->id,
            'voucher_id'      => $voucherId,
            'created_by'      => Auth::id(),
        ]);

        // قفل آخر شهادة يمنع تكرار أرقام الأسهم عند إصدارين متزامنين
        $lastSerial = (int) ShareCertificate::query()->orderByDesc('serial_to')->lockForUpdate()->value('serial_to');
        $this->issueCertificate($movement, $lastSerial + 1, $shares);

        return $movement;
    }

    /**
     * إلغاء إثبات أسهم لأن سداده تغيّر، بشرط أن تكون ما زالت كاملة في يد العضو
     */
    public function revokeIssue(ShareMovement $movement): void
    {
        $this->assertDateIsOpen($movement->effective_date->toDateString());

        $certificate = ShareCertificate::query()
            ->active()
            ->where('movement_id', $movement->id)
            ->where('member_id', $movement->member_id)
            ->where('shares_count', $movement->shares)
            ->first();

        if ($certificate === null) {
            throw ValidationException::withMessages([
                'subscription' => ['لا يمكن تغيير هذا السداد لأن العضو تنازل عن أسهم منه أو استردها.'],
            ]);
        }

        $this->cancelCertificate($certificate, now()->toDateString(), 'تغيّر سداد قيمة الأسهم');
        $movement->delete();
    }

    /**
     * نقل أسهم بين عضوين بأرقامها وقيمتها المدفوعة
     *
     * @return float القيمة المدفوعة للأسهم المنقولة
     */
    public function transfer(MemberRequest $request, string $date): float
    {
        $this->assertDateIsOpen($date);
        $this->assertAfterLastMovement((int) $request->member_id, $date);

        $remaining = (int) $request->shares_count;
        $amount = 0.0;

        $certificates = ShareCertificate::query()
            ->active()
            ->where('member_id', $request->member_id)
            ->orderByDesc('serial_to')
            ->lockForUpdate()
            ->get();

        foreach ($certificates as $certificate) {
            if ($remaining === 0) {
                break;
            }

            $moved = min($remaining, $certificate->shares_count);
            $kept = $certificate->shares_count - $moved;
            $remaining -= $moved;
            $amount += $moved * (float) $certificate->unit_value;

            $this->cancelCertificate($certificate, $date, "تنازل بالطلب {$request->number}");
            $this->recordOut($request, MovementType::TransferOut, $certificate, $moved, $date);

            // الأرقام الأخيرة تنتقل، والباقي للعضو بشهادة جديدة بأرقامه نفسها
            if ($kept > 0) {
                $this->createCertificate($certificate->member_id, $certificate->serial_from, $kept, (float) $certificate->unit_value, $date, $certificate->movement_id);
            }

            $incoming = ShareMovement::create([
                'member_id'      => $request->to_member_id,
                'type'           => MovementType::TransferIn,
                'shares'         => $moved,
                'unit_value'     => $certificate->unit_value,
                'effective_date' => $date,
                'counts_from'    => $this->countsFrom($date),
                'request_id'     => $request->id,
                'created_by'     => Auth::id(),
            ]);
            $this->issueCertificate($incoming, $certificate->serial_from + $kept, $moved);
        }

        if ($remaining > 0) {
            throw ValidationException::withMessages([
                'shares_count' => ['عدد الأسهم المطلوب التنازل عنها أكبر من أسهم العضو المكتملة.'],
            ]);
        }

        return round($amount, 2);
    }

    /**
     * سحب كل أسهم العضو عند خروجه وإلغاء شهاداته
     */
    public function withdrawAll(MemberRequest $request, string $date): void
    {
        $this->assertDateIsOpen($date);
        $this->assertAfterLastMovement((int) $request->member_id, $date);

        $certificates = ShareCertificate::query()
            ->active()
            ->where('member_id', $request->member_id)
            ->lockForUpdate()
            ->get();

        foreach ($certificates as $certificate) {
            $this->cancelCertificate($certificate, $date, "خروج من العضوية بالطلب {$request->number}");
            $this->recordOut($request, MovementType::Withdrawal, $certificate, $certificate->shares_count, $date);
        }
    }

    /**
     * رفض ما يجعل العضو يتجاوز الحد الأعلى للملكية. المؤسسون مستثنون.
     */
    public function assertOwnershipLimit(Member $member, int $newShares, ?ShareTerms $terms, bool $addsToTotal): void
    {
        $limit = $terms?->max_ownership_percent;

        if ($limit === null || $member->is_founder) {
            return;
        }

        $total = (int) ShareMovement::sum('shares') + $this->unissuedShares() + ($addsToTotal ? $newShares : 0);
        $owned = $member->sharesBalance() + $this->unissuedShares($member->id) + $newShares;

        if ($total > 0 && $owned * 100 > $total * (float) $limit) {
            throw ValidationException::withMessages([
                'shares_count' => ["يصبح للعضو {$owned} سهم من أصل {$total}، وهذا يتجاوز الحد الأعلى للملكية (" . (float) $limit . '%).'],
            ]);
        }
    }

    /**
     * تحديث حالة العضوية من رصيد الأسهم الفعلي
     */
    public function refreshMembership(Member $member): void
    {
        $member->refresh();

        if (in_array($member->status, [MemberStatus::Suspended, MemberStatus::Left], true)) {
            return;
        }

        if ($member->sharesBalance() <= 0) {
            $member->update(['status' => MemberStatus::Pending, 'joined_at' => null]);

            return;
        }

        $joinedAt = $member->movements()
            ->where('shares', '>', 0)
            ->when($member->left_at, fn ($q) => $q->whereDate('effective_date', '>=', $member->left_at->toDateString()))
            ->min('effective_date');

        $member->update(['status' => MemberStatus::Active, 'joined_at' => $joinedAt]);
    }

    /**
     * أسهم كل عضو مضروبة في شهور ملكيتها خلال الفترة.
     * من خرج خلال الفترة لا نصيب له فيها، ومن خرج ثم عاد يُحسب من عودته.
     *
     * @return array<int, array{share_months: int, shares_at_end: int}>
     */
    public function shareMonths(string $from, string $to): array
    {
        $months = [];
        for ($month = CarbonImmutable::parse($from); $month->toDateString() <= $to; $month = $month->startOfMonth()->addMonth()) {
            $months[] = $month->toDateString();
        }

        $result = [];
        $movements = ShareMovement::query()
            ->whereDate('effective_date', '<=', $to)
            ->orderBy('effective_date')
            ->orderBy('id')
            ->get(['id', 'member_id', 'type', 'shares', 'effective_date', 'counts_from'])
            ->groupBy('member_id');

        foreach ($movements as $memberId => $rows) {
            $lastExit = $rows->keys()->last(fn (int $key): bool => $rows[$key]->type === MovementType::Withdrawal);
            $current = $lastExit === null ? $rows : $rows->slice($lastExit + 1);

            $shareMonths = 0;
            foreach ($months as $month) {
                $shareMonths += (int) $current
                    ->filter(fn (ShareMovement $m): bool => $m->counts_from->toDateString() <= $month)
                    ->sum('shares');
            }

            $sharesAtEnd = (int) $current->sum('shares');

            if ($shareMonths > 0 || $sharesAtEnd > 0) {
                $result[(int) $memberId] = ['share_months' => $shareMonths, 'shares_at_end' => $sharesAtEnd];
            }
        }

        return $result;
    }

    /**
     * أسهم مشترك فيها ولم يكتمل سدادها بعد
     */
    protected function unissuedShares(?int $memberId = null): int
    {
        $open = ShareSubscription::query()
            ->where('status', SubscriptionStatus::Open->value)
            ->when($memberId, fn ($q) => $q->where('member_id', $memberId));

        $subscribed = (int) (clone $open)->sum('shares_count');
        $issued = (int) ShareMovement::query()->whereIn('subscription_id', (clone $open)->select('id'))->sum('shares');

        return $subscribed - $issued;
    }

    /**
     * خروج الأسهم بتاريخ يسبق دخولها يُفسد احتساب الشهور
     */
    protected function assertAfterLastMovement(int $memberId, string $date): void
    {
        $last = substr((string) ShareMovement::query()->where('member_id', $memberId)->max('effective_date'), 0, 10);

        if ($last !== '' && $date < $last) {
            throw ValidationException::withMessages([
                'effective_date' => ["التاريخ يسبق آخر حركة على أسهم العضو ({$last})."],
            ]);
        }
    }

    protected function recordOut(MemberRequest $request, MovementType $type, ShareCertificate $certificate, int $shares, string $date): void
    {
        ShareMovement::create([
            'member_id'      => $certificate->member_id,
            'type'           => $type,
            'shares'         => -$shares,
            'unit_value'     => $certificate->unit_value,
            'effective_date' => $date,
            'counts_from'    => $this->countsFrom($date),
            'request_id'     => $request->id,
            'created_by'     => Auth::id(),
        ]);
    }

    protected function issueCertificate(ShareMovement $movement, int $serialFrom, int $shares): ShareCertificate
    {
        return $this->createCertificate(
            (int) $movement->member_id,
            $serialFrom,
            $shares,
            (float) $movement->unit_value,
            $movement->effective_date->toDateString(),
            $movement->id
        );
    }

    protected function createCertificate(int $memberId, int $serialFrom, int $shares, float $unitValue, string $date, ?int $movementId): ShareCertificate
    {
        return ShareCertificate::create([
            'number'       => $this->sequences->generateNumber('shr_certificate', null, null, $date),
            'member_id'    => $memberId,
            'serial_from'  => $serialFrom,
            'serial_to'    => $serialFrom + $shares - 1,
            'shares_count' => $shares,
            'unit_value'   => $unitValue,
            'issued_at'    => $date,
            'status'       => ShareCertificate::ACTIVE,
            'movement_id'  => $movementId,
        ]);
    }

    protected function cancelCertificate(ShareCertificate $certificate, string $date, string $reason): void
    {
        $certificate->update([
            'status'        => ShareCertificate::CANCELLED,
            'cancelled_at'  => $date,
            'cancel_reason' => $reason,
        ]);
    }
}
