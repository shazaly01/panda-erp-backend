<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services;

use App\Modules\Loyalty\Enums\PointMovementType;
use App\Modules\Loyalty\Models\LoyaltyInvoice;
use App\Modules\Loyalty\Models\LoyaltySettings;
use App\Modules\Loyalty\Models\OfferUse;
use App\Modules\Loyalty\Models\PointMovement;
use App\Modules\Loyalty\Models\RedemptionApproval;
use App\Modules\Loyalty\Models\Segment;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * تقارير المدير: هل ربح العرض، وكم علينا من نقاط، وما يستحق المراجعة عند الكاشير
 */
class LoyaltyReportService
{
    /** من هذا العدد في اليوم الواحد عند كاشير واحد تستحق فواتير العضو المراجعة */
    public const REPEATED_INVOICES = 3;

    private const LIMIT = 100;

    public function __construct(
        protected PointsLedger $ledger,
        protected LiabilityService $liability
    ) {}

    /**
     * نتيجة كل عرض: مبيعات السطور المستفيدة وتكلفتها وربحها بعد الخصم، ولكل شريحة
     *
     * @return list<array<string, mixed>>
     */
    public function offers(CarbonInterface $from, CarbonInterface $to): array
    {
        $rows = OfferUse::query()
            ->whereBetween('used_at', [$from, $to])
            ->groupBy('offer_id', 'segment_id')
            ->selectRaw('offer_id, segment_id, COUNT(*) as invoices, SUM(times) as times, SUM(discount_amount) as discount, SUM(sales_amount) as sales, SUM(cost_amount) as cost')
            ->with('offer')
            ->get();
        $segments = Segment::withTrashed()->pluck('name', 'id');

        return $rows->groupBy('offer_id')
            ->map(fn (Collection $group): array => [
                'offer_id'   => $group->first()->offer_id,
                'offer_name' => $group->first()->offer?->name,
                'status'     => $group->first()->offer?->status()->value,
                ...$this->offerFigures($group),
                'segments'   => $group->map(fn (OfferUse $row): array => [
                    'segment_id'   => $row->segment_id,
                    'segment_name' => $segments[$row->segment_id] ?? 'غير الأعضاء',
                    ...$this->offerFigures(collect([$row])),
                ])->values()->all(),
            ])
            ->sortByDesc('sales')
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function liability(CarbonInterface $from, CarbonInterface $to): array
    {
        $settings = LoyaltySettings::current();
        $points = $this->liability->outstandingPoints();
        $expiring = $this->ledger->totalExpiringWithin(MemberPresenter::EXPIRY_NOTICE_DAYS);
        $moved = PointMovement::query()
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('type')
            ->selectRaw('type, SUM(points) as total')
            ->toBase()
            ->pluck('total', 'type');

        return [
            'outstanding_points' => $points,
            'outstanding_value'  => round($points * (float) $settings->point_value, 2),
            'point_value'        => (float) $settings->point_value,
            'expiring_points'    => $expiring,
            'expiring_value'     => round($expiring * (float) $settings->point_value, 2),
            'expiring_in_days'   => MemberPresenter::EXPIRY_NOTICE_DAYS,
            'period'             => collect(PointMovementType::cases())
                ->mapWithKeys(fn (PointMovementType $type): array => [$type->value => round((float) ($moved[$type->value] ?? 0), 4)])
                ->all(),
        ];
    }

    /**
     * ما يستحق نظرة المدير. ليس اتهاماً، فلكل سطر تفسير محتمل
     *
     * @return array<string, mixed>
     */
    public function review(CarbonInterface $from, CarbonInterface $to): array
    {
        $repeated = LoyaltyInvoice::query()
            ->whereNotNull('member_id')
            ->whereNull('voided_at')
            ->where('points_earned', '>', 0)
            ->whereBetween('sold_at', [$from, $to])
            ->groupByRaw('member_id, cashier_id, DATE(sold_at)')
            ->havingRaw('COUNT(*) >= ?', [self::REPEATED_INVOICES])
            ->selectRaw('member_id, cashier_id, DATE(sold_at) as day, COUNT(*) as invoices, SUM(points_earned) as points')
            ->orderByDesc('invoices')
            ->limit(self::LIMIT)
            ->with(['member.partner', 'cashier'])
            ->get();

        $adjustments = PointMovement::query()
            ->where('type', PointMovementType::Adjust)
            ->whereBetween('created_at', [$from, $to])
            ->with(['member.partner', 'creator'])
            ->latest('id')
            ->limit(self::LIMIT)
            ->get();

        $approvals = RedemptionApproval::query()
            ->whereNotNull('used_at')
            ->whereBetween('used_at', [$from, $to])
            ->groupBy('cashier_id', 'supervisor_id')
            ->selectRaw('cashier_id, supervisor_id, COUNT(*) as times, SUM(amount) as total')
            ->orderByDesc('total')
            ->limit(self::LIMIT)
            ->with(['cashier', 'supervisor'])
            ->get();

        return [
            'repeated_invoices' => $repeated->map(fn (LoyaltyInvoice $row): array => [
                'member_id'     => $row->member_id,
                'member_number' => $row->member?->member_number,
                'member_name'   => $row->member?->partner?->name,
                'cashier'       => $this->userName($row->cashier),
                'day'           => $row->day,
                'invoices'      => (int) $row->invoices,
                'points'        => round((float) $row->points, 4),
            ])->all(),
            'adjustments' => $adjustments->map(fn (PointMovement $row): array => [
                'member_id'     => $row->member_id,
                'member_number' => $row->member?->member_number,
                'member_name'   => $row->member?->partner?->name,
                'points'        => (float) $row->points,
                'reason'        => $row->reason,
                'created_by'    => $this->userName($row->creator),
                'created_at'    => $row->created_at?->toIso8601String(),
            ])->all(),
            'approvals' => $approvals->map(fn (RedemptionApproval $row): array => [
                'cashier'    => $this->userName($row->cashier),
                'supervisor' => $this->userName($row->supervisor),
                'times'      => (int) $row->times,
                'total'      => round((float) $row->total, 2),
            ])->all(),
        ];
    }

    /**
     * @param Collection<int, OfferUse> $rows
     * @return array<string, float|int>
     */
    protected function offerFigures(Collection $rows): array
    {
        $sales = round((float) $rows->sum('sales'), 2);
        $cost = round((float) $rows->sum('cost'), 2);

        return [
            'invoices'       => (int) $rows->sum('invoices'),
            'times'          => (int) $rows->sum('times'),
            'discount'       => round((float) $rows->sum('discount'), 2),
            'sales'          => $sales,
            'cost'           => $cost,
            'profit'         => round($sales - $cost, 2),
            'profit_percent' => $sales > 0 ? round(($sales - $cost) / $sales * 100, 2) : 0.0,
        ];
    }

    protected function userName(?\App\Models\User $user): ?string
    {
        return $user?->full_name ?? $user?->username;
    }
}
