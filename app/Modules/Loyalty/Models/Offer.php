<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Models;

use App\Models\User;
use App\Modules\Loyalty\Enums\DiscountType;
use App\Modules\Loyalty\Enums\OfferAudience;
use App\Modules\Loyalty\Enums\OfferItemRole;
use App\Modules\Loyalty\Enums\OfferStatus;
use App\Modules\Loyalty\Enums\OfferType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * عرض سعر أو هدية، بفترة وجمهور وحدود استخدام. ما استُخدم منه لا يتغير محتواه، فتبقى الفواتير السابقة مفهومة
 */
class Offer extends Model
{
    use SoftDeletes;

    protected $table = 'loy_offers';

    protected $fillable = [
        'name',
        'type',
        'discount_type',
        'discount_value',
        'audience',
        'code',
        'starts_at',
        'ends_at',
        'stopped_at',
        'max_per_invoice',
        'max_per_member',
        'max_uses',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'type'            => OfferType::class,
            'discount_type'   => DiscountType::class,
            'discount_value'  => 'decimal:4',
            'audience'        => OfferAudience::class,
            'starts_at'       => 'datetime',
            'ends_at'         => 'datetime',
            'stopped_at'      => 'datetime',
            'max_per_invoice' => 'integer',
            'max_per_member'  => 'integer',
            'max_uses'        => 'integer',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(OfferItem::class, 'offer_id')->orderBy('id');
    }

    public function segments(): BelongsToMany
    {
        return $this->belongsToMany(Segment::class, 'loy_offer_segments', 'offer_id', 'segment_id')->withTrashed();
    }

    public function uses(): HasMany
    {
        return $this->hasMany(OfferUse::class, 'offer_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * ما كان سارياً في لحظة معيّنة. العرض المُنشأ بعد البيع بتاريخ بداية سابق لا يدخل فواتير قديمة
     */
    public function scopeRunningAt(Builder $query, CarbonInterface $at): Builder
    {
        return $query
            ->where('starts_at', '<=', $at)
            ->where('created_at', '<=', $at)
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $at))
            ->where(fn (Builder $q) => $q->whereNull('stopped_at')->orWhere('stopped_at', '>', $at));
    }

    public function scopeInStatus(Builder $query, OfferStatus $status): Builder
    {
        $now = now();

        return match ($status) {
            OfferStatus::Stopped   => $query->whereNotNull('stopped_at'),
            OfferStatus::Scheduled => $query->whereNull('stopped_at')->where('starts_at', '>', $now),
            OfferStatus::Ended     => $query->whereNull('stopped_at')->where('ends_at', '<', $now),
            OfferStatus::Active    => $query->whereNull('stopped_at')->where('starts_at', '<=', $now)
                ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now)),
        };
    }

    public function status(): OfferStatus
    {
        return match (true) {
            $this->stopped_at !== null                             => OfferStatus::Stopped,
            $this->starts_at->isFuture()                           => OfferStatus::Scheduled,
            $this->ends_at !== null && $this->ends_at->isPast()    => OfferStatus::Ended,
            default                                                => OfferStatus::Active,
        };
    }

    public function hasLimit(): bool
    {
        return $this->max_uses !== null || $this->max_per_member !== null;
    }

    /**
     * @return Collection<int, OfferItem>
     */
    public function itemsWithRole(OfferItemRole $role): Collection
    {
        return $this->items->where('role', $role)->values();
    }
}
