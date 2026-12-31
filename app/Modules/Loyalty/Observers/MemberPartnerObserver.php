<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Observers;

use App\Modules\Core\Models\Partner;
use App\Modules\Loyalty\Models\Member;
use App\Modules\Loyalty\Services\MemberService;
use Illuminate\Validation\ValidationException;

/**
 * بيانات العضو هي بيانات العميل نفسه: هاتفه يتبعها، ولا يُحذف العميل وله عضوية.
 * لا أثر له على عميل بلا عضوية
 */
class MemberPartnerObserver
{
    public function __construct(
        protected MemberService $members
    ) {}

    public function updating(Partner $partner): void
    {
        if (! $partner->isDirty('phone')) {
            return;
        }

        $member = Member::withTrashed()->where('partner_id', $partner->id)->first();

        if ($member !== null) {
            $this->members->changePhone($member, $partner->phone);
        }
    }

    public function deleting(Partner $partner): void
    {
        if (Member::withTrashed()->where('partner_id', $partner->id)->exists()) {
            throw ValidationException::withMessages([
                'partner' => ["لا يمكن حذف العميل ({$partner->name}) لأنه عضو في برنامج الولاء. أوقف عضويته بدلاً من ذلك."],
            ]);
        }
    }
}
