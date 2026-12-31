<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services;

use App\Models\User;
use App\Modules\Loyalty\Enums\ApprovalMode;
use App\Modules\Loyalty\Models\LoyaltyInvoice;
use App\Modules\Loyalty\Models\LoyaltySettings;
use App\Modules\Loyalty\Models\Member;
use App\Modules\Loyalty\Models\RedemptionApproval;
use App\Modules\Loyalty\Models\SupervisorPin;
use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * الدفع بالنقاط: شروطه، وموافقة مشرف حاضر برمزه السري. من يحصّل لا يوافق لنفسه
 */
class RedemptionService
{
    public const PERMISSION = 'loyalty.redemptions.approve';

    public function __construct(
        protected PointsLedger $ledger
    ) {}

    /**
     * من يستطيع الموافقة غير الكاشير نفسه
     *
     * @return Collection<int, array{id: int, name: string, has_pin: bool}>
     */
    public function approvers(int $cashierId): Collection
    {
        $withPin = SupervisorPin::query()->pluck('user_id')->flip();

        return User::query()
            ->where('status', 'active')
            ->whereKeyNot($cashierId)
            ->where(fn (Builder $q) => $q
                ->whereHas('roles', fn (Builder $role) => $role->where('name', 'Super Admin')
                    ->orWhereHas('permissions', fn (Builder $p) => $p->where('name', self::PERMISSION)))
                ->orWhereHas('permissions', fn (Builder $p) => $p->where('name', self::PERMISSION)))
            ->orderBy('full_name')
            ->get()
            ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->full_name ?? $user->username, 'has_pin' => isset($withPin[$user->id])]);
    }

    /**
     * المشرف وحده يضع رمزه، بعد تأكيد كلمة مرور حسابه
     */
    public function setPin(User $user, string $pin, string $password): void
    {
        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['password' => ['كلمة المرور غير صحيحة.']]);
        }

        SupervisorPin::query()->updateOrCreate(
            ['user_id' => $user->id],
            ['pin_hash' => $pin, 'failed_attempts' => 0, 'locked_until' => null]
        );
    }

    /**
     * موافقة صالحة لدقائق، لعضو ومبلغ محددين، ومرة واحدة
     */
    public function approve(User $supervisor, string $pin, Member $member, float $amount, int $cashierId): RedemptionApproval
    {
        if ($supervisor->id === $cashierId) {
            throw ValidationException::withMessages(['supervisor_id' => ['لا توافق لنفسك. اطلب مشرفاً آخر.']]);
        }

        if ($supervisor->status !== 'active' || ! $supervisor->can(self::PERMISSION)) {
            throw ValidationException::withMessages(['supervisor_id' => ['هذا المستخدم ليست له صلاحية الموافقة.']]);
        }

        $this->verifyPin($supervisor, $pin);

        return RedemptionApproval::create([
            'token'         => (string) Str::uuid(),
            'member_id'     => $member->id,
            'amount'        => round($amount, 2),
            'cashier_id'    => $cashierId,
            'supervisor_id' => $supervisor->id,
            'expires_at'    => now()->addMinutes((int) config('loyalty.approval_ttl_minutes')),
        ]);
    }

    /**
     * فحص زيادة المدفوع بالنقاط في فاتورة، واستهلاك موافقتها. يُستدعى والعضو مقفول
     *
     * @param LoyaltyInvoice $row ما سُجّل للفاتورة من قبل. الجديد وحده يحتاج رصيداً وموافقة
     * @param float $amount المدفوع بالنقاط في الفاتورة كلها، بعملتها
     * @param float $points نقاط هذا المبلغ كله
     */
    public function authorize(SalesInvoice $invoice, LoyaltyInvoice $row, Member $member, float $amount, float $points, ?string $token, int $cashierId): void
    {
        $settings = LoyaltySettings::current();
        $increase = round($amount - (float) $row->redeemed_amount, 2);
        $newPoints = round($points - (float) $row->points_redeemed, 4);

        if (! $member->is_active) {
            $this->reject('عضوية العميل موقوفة، فلا يُصرف من نقاطه.');
        }

        $maximum = self::maximumFor($settings, (float) $invoice->total_amount);

        if ($amount > $maximum + 0.009) {
            $this->reject("أقصى ما يُدفع بالنقاط من هذه الفاتورة {$maximum}.");
        }

        if ($points + PointsLedger::EPSILON < (float) $settings->min_redeem_points) {
            $this->reject('أقل ما يُصرف في المرة ' . (float) $settings->min_redeem_points . ' نقطة.');
        }

        $balance = $this->ledger->balance($member->id, true);

        if ($newPoints > $balance + PointsLedger::EPSILON) {
            $this->reject("رصيد العضو {$balance} نقطة لا يكفي، والمطلوب {$newPoints}.");
        }

        if ($this->needsApproval($settings, $increase * ((float) $invoice->exchange_rate ?: 1.0))) {
            $this->consumeApproval($invoice, $member, $increase, $token, $cashierId);
        }
    }

    /**
     * أقصى ما يُدفع بالنقاط من فاتورة بهذا الإجمالي، مهما كان الرصيد
     */
    public static function maximumFor(LoyaltySettings $settings, float $total): float
    {
        return round($total * (float) $settings->max_redeem_percent / 100, 2);
    }

    public function needsApproval(LoyaltySettings $settings, float $baseAmount): bool
    {
        return match ($settings->approval_mode) {
            ApprovalMode::Always => true,
            ApprovalMode::Above  => $baseAmount > (float) $settings->approval_above,
            ApprovalMode::Never  => false,
        };
    }

    protected function consumeApproval(SalesInvoice $invoice, Member $member, float $amount, ?string $token, int $cashierId): void
    {
        $approval = $token !== null
            ? RedemptionApproval::query()->where('token', $token)->lockForUpdate()->first()
            : null;

        $problem = match (true) {
            $approval === null                         => 'الدفع بالنقاط يحتاج موافقة مشرف.',
            $approval->used_at !== null                => 'استُخدمت هذه الموافقة من قبل. اطلب موافقة جديدة.',
            $approval->expires_at->isPast()            => 'انتهت مدة الموافقة. اطلب موافقة جديدة.',
            $approval->member_id !== $member->id       => 'الموافقة لعضو آخر.',
            $approval->cashier_id !== $cashierId       => 'الموافقة أُعطيت لكاشير آخر.',
            $amount > (float) $approval->amount + 0.009 => 'المبلغ أكبر مما وافق عليه المشرف. اطلب موافقة جديدة.',
            default                                    => null,
        };

        if ($problem !== null) {
            throw ValidationException::withMessages(['approval_token' => [$problem]]);
        }

        $approval->update(['used_at' => now(), 'sales_invoice_id' => $invoice->id]);
    }

    /**
     * عدد المحاولات الخاطئة يُحفظ ولو رُفض الطلب، لذلك الخطأ يُرمى بعد انتهاء المعاملة لا داخلها
     */
    protected function verifyPin(User $supervisor, string $pin): void
    {
        $problem = DB::transaction(function () use ($supervisor, $pin): ?string {
            $record = SupervisorPin::query()->where('user_id', $supervisor->id)->lockForUpdate()->first();

            if ($record === null) {
                return 'لم يضع هذا المشرف رمزه السري بعد.';
            }

            if ($record->isLocked()) {
                return "الرمز موقوف مؤقتاً لكثرة المحاولات. حاول بعد {$record->locked_until->format('H:i')}.";
            }

            if (Hash::check($pin, $record->pin_hash)) {
                $record->update(['failed_attempts' => 0, 'locked_until' => null]);

                return null;
            }

            $attempts = $record->failed_attempts + 1;
            $locked = $attempts >= (int) config('loyalty.pin_max_attempts');
            $record->update([
                'failed_attempts' => $locked ? 0 : $attempts,
                'locked_until'    => $locked ? now()->addMinutes((int) config('loyalty.pin_lock_minutes')) : null,
            ]);

            return 'الرمز السري غير صحيح.';
        });

        if ($problem !== null) {
            throw ValidationException::withMessages(['pin' => [$problem]]);
        }
    }

    protected function reject(string $message): never
    {
        throw ValidationException::withMessages(['payments' => [$message]]);
    }
}
