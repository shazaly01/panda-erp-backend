<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services;

use App\Modules\Core\Enums\PartnerType;
use App\Modules\Core\Models\Partner;
use App\Modules\Core\Services\PartnerService;
use App\Modules\Core\Services\SequenceService;
use App\Modules\Core\Support\PhoneNumber;
use App\Modules\Loyalty\Models\LoyaltySettings;
use App\Modules\Loyalty\Models\Member;
use App\Modules\Sales\Models\PosTerminal;
use App\Modules\Sales\Models\SalesInvoice;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * العضوية: هاتف واحد لعضو واحد في شريحة واحدة، ولا تتغير الشريحة إلا بنقل مسجَّل بسببه
 */
class MemberService
{
    public function __construct(
        protected PartnerService $partners,
        protected SequenceService $sequences,
        protected LevelService $levels
    ) {}

    public function normalizePhone(?string $phone): string
    {
        return PhoneNumber::normalize($phone, $this->country());
    }

    public function isValidPhone(string $normalized): bool
    {
        return PhoneNumber::isValid($normalized, $this->country());
    }

    /**
     * العضو الذي تُحسب له الفاتورة. العميل العام لنقطة البيع ليس عضواً ولو سُجّل قبل تعيينه عاماً
     */
    public function activeForPartner(int $partnerId): ?Member
    {
        $member = Member::query()->with(['segment', 'level'])->where('partner_id', $partnerId)->where('is_active', true)->first();

        return $member !== null && ! $this->isWalkInPartner($partnerId) ? $member : null;
    }

    public function findByPhone(string $phone): ?Member
    {
        return Member::query()->where('phone', $this->normalizePhone($phone))->first();
    }

    /**
     * عملاء مسجلون بالهاتف نفسه مهما كانت صيغة كتابته
     *
     * @return Collection<int, Partner>
     */
    public function partnersWithPhone(string $normalized): Collection
    {
        if ($normalized === '') {
            return new Collection();
        }

        return Partner::query()
            ->customers()
            ->active()
            ->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', ''), ')', '') LIKE ?", ['%' . PhoneNumber::subscriber($normalized)])
            ->orderBy('id')
            ->get()
            ->filter(fn (Partner $partner): bool => $this->normalizePhone($partner->phone) === $normalized)
            ->values();
    }

    /**
     * تسجيل سريع من الكاشير: يستخدم ملف العميل الموجود بالهاتف نفسه بدل تكراره
     *
     * @param array{name?: string|null, phone: string, segment_id: int, partner_id?: int|null} $data
     */
    public function quickEnroll(array $data, int $userId): Member
    {
        return DB::transaction(function () use ($data, $userId): Member {
            $phone = $this->normalizePhone($data['phone']);
            $partners = $this->partnersWithPhone($phone);

            if (! empty($data['partner_id'])) {
                $partners = $partners->where('id', (int) $data['partner_id']);

                if ($partners->isEmpty()) {
                    throw ValidationException::withMessages(['partner_id' => ['العميل المختار ليس مسجلاً بهذا الهاتف.']]);
                }
            }

            $partner = $partners->first();

            $partner ??= $this->partners->create([
                'type'        => PartnerType::PERSON->value,
                'name'        => trim((string) $data['name']),
                'phone'       => PhoneNumber::toLocal($phone, $this->country()),
                'is_customer' => true,
                'is_supplier' => false,
            ]);

            return $this->enroll($partner, (int) $data['segment_id'], $userId);
        });
    }

    public function enroll(Partner $partner, int $segmentId, int $userId): Member
    {
        $reason = $this->rejectionReason($partner);

        if ($reason !== null) {
            throw ValidationException::withMessages(['partner_id' => [$reason]]);
        }

        return DB::transaction(fn (): Member => Member::create([
            'member_number'     => $this->sequences->generateNumber('loy_member'),
            'partner_id'        => $partner->id,
            'phone'             => $this->normalizePhone($partner->phone),
            'segment_id'        => $segmentId,
            'level_id'          => $this->levels->levelFor(0)?->id,
            'joined_at'         => now(),
            'first_purchase_at' => $this->firstPurchaseAt($partner->id),
            'is_active'         => true,
            'created_by'        => $userId,
            'updated_by'        => $userId,
        ]));
    }

    /**
     * تسجيل عملاء حاليين دفعة واحدة. من لا يصلح يُتخطى ويُذكر سببه
     *
     * @param array<int, int> $partnerIds
     * @return array{enrolled: int, skipped: array<int, array{partner_id: int, name: string, reason: string}>}
     */
    public function bulkEnroll(array $partnerIds, int $segmentId, int $userId): array
    {
        $enrolled = 0;
        $skipped = [];

        foreach (Partner::query()->whereIn('id', $partnerIds)->orderBy('id')->get() as $partner) {
            $reason = $this->rejectionReason($partner);

            if ($reason !== null) {
                $skipped[] = ['partner_id' => $partner->id, 'name' => $partner->name, 'reason' => $reason];
                continue;
            }

            $this->enroll($partner, $segmentId, $userId);
            $enrolled++;
        }

        return ['enrolled' => $enrolled, 'skipped' => $skipped];
    }

    /**
     * النقل بين الشرائح: لا يتكرر قبل المدة المحددة، حتى لا يُستغل لجمع عروض الشرائح كلها
     */
    public function transfer(Member $member, int $segmentId, string $reason, int $userId): Member
    {
        return DB::transaction(function () use ($member, $segmentId, $reason, $userId): Member {
            $member = Member::query()->whereKey($member->id)->lockForUpdate()->firstOrFail();

            if ($member->segment_id === $segmentId) {
                throw ValidationException::withMessages(['segment_id' => ['العضو في هذه الشريحة بالفعل.']]);
            }

            $minDays = LoyaltySettings::current()->transfer_min_days;
            $last = $member->transfers()->latest('id')->first();
            $allowedAt = $last?->created_at->copy()->addDays($minDays);

            if ($allowedAt !== null && $allowedAt->isFuture()) {
                throw ValidationException::withMessages([
                    'segment_id' => ["نُقل العضو آخر مرة في {$last->created_at->toDateString()}، ويمكن نقله مجدداً بعد {$allowedAt->toDateString()}."],
                ]);
            }

            $member->transfers()->create([
                'from_segment_id' => $member->segment_id,
                'to_segment_id'   => $segmentId,
                'reason'          => $reason,
                'created_by'      => $userId,
            ]);
            $member->update(['segment_id' => $segmentId, 'updated_by' => $userId]);

            return $member;
        });
    }

    /**
     * تغيّر هاتف العميل يغيّر هوية عضويته، فيُرفض ما يكرر عضواً آخر أو يترك العضو بلا هاتف
     */
    public function changePhone(Member $member, ?string $phone): void
    {
        $normalized = $this->normalizePhone($phone);

        if ($normalized === $member->phone) {
            return;
        }

        if (! $this->isValidPhone($normalized)) {
            throw ValidationException::withMessages(['phone' => ['هذا العميل عضو في برنامج الولاء، فيلزمه رقم هاتف واحد صحيح.']]);
        }

        $owner = Member::withTrashed()->where('phone', $normalized)->whereKeyNot($member->id)->first();

        if ($owner !== null) {
            throw ValidationException::withMessages(['phone' => ["الهاتف مسجل للعضو {$owner->partner?->name} ({$owner->member_number})."]]);
        }

        $member->update(['phone' => $normalized]);
    }

    /**
     * أول شراء يحوّل العميل المحتمل إلى فعلي
     */
    public function markPurchase(Member $member, CarbonInterface $at): void
    {
        if ($member->first_purchase_at === null || $member->first_purchase_at->gt($at)) {
            $member->update(['first_purchase_at' => $at]);
        }
    }

    /**
     * إلغاء الفاتورة الوحيدة يعيد العميل محتملاً
     */
    public function refreshFirstPurchase(Member $member, ?int $exceptInvoiceId = null): void
    {
        $member->update(['first_purchase_at' => $this->firstPurchaseAt($member->partner_id, $exceptInvoiceId)]);
    }

    /**
     * سبب عدم صلاحية العميل للعضوية، أو null إن كان صالحاً
     */
    protected function rejectionReason(Partner $partner): ?string
    {
        if (! $partner->is_customer || ! $partner->isActive()) {
            return 'ليس عميلاً نشطاً.';
        }

        if ($this->isWalkInPartner($partner->id)) {
            return 'هذا هو العميل العام لنقطة بيع، ولا يمثل شخصاً واحداً.';
        }

        if (Member::withTrashed()->where('partner_id', $partner->id)->exists()) {
            return 'مسجل في برنامج الولاء من قبل.';
        }

        $phone = $this->normalizePhone($partner->phone);

        if (! $this->isValidPhone($phone)) {
            return $phone === '' ? 'لا يوجد رقم هاتف في ملف العميل.' : 'رقم الهاتف في ملف العميل غير صحيح أو أكثر من رقم.';
        }

        $owner = Member::withTrashed()->with('partner')->where('phone', $phone)->first();

        return $owner !== null ? "الهاتف مسجل للعضو {$owner->partner?->name} ({$owner->member_number})." : null;
    }

    protected function isWalkInPartner(int $partnerId): bool
    {
        return PosTerminal::query()->where('default_partner_id', $partnerId)->exists();
    }

    protected function firstPurchaseAt(int $partnerId, ?int $exceptInvoiceId = null): ?string
    {
        return SalesInvoice::query()
            ->where('partner_id', $partnerId)
            ->where('posting_status', 'posted')
            ->when($exceptInvoiceId, fn (Builder $q, int $id) => $q->whereKeyNot($id))
            ->min('invoice_date');
    }

    protected function country(): string
    {
        return (string) config('loyalty.country_code');
    }
}
