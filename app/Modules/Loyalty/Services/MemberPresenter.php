<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services;

use App\Modules\Loyalty\Http\Resources\MemberResource;
use App\Modules\Loyalty\Models\LoyaltySettings;
use App\Modules\Loyalty\Models\Member;

/**
 * بطاقة العضو كما يراها الكاشير: من هو، وكم نقاطه وكم تساوي، وما الذي يقوله له
 */
class MemberPresenter
{
    public const EXPIRY_NOTICE_DAYS = 30;

    public function __construct(
        protected PointsLedger $ledger,
        protected LevelService $levels
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function card(Member $member): array
    {
        $member->loadMissing(['partner', 'segment', 'level']);
        $settings = LoyaltySettings::current();
        $balance = $this->ledger->balance($member->id);

        return [
            ...(new MemberResource($member))->resolve(),
            'points_balance'   => $balance,
            'points_value'     => $settings->worth($balance),
            'expiring_points'  => $this->ledger->expiringWithin($member->id, self::EXPIRY_NOTICE_DAYS),
            'expiring_in_days' => self::EXPIRY_NOTICE_DAYS,
            'next_level'       => $this->levels->next($member),
        ];
    }
}
