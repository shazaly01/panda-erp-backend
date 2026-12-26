<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Models;

use App\Modules\Accounting\Contracts\VoucherSettleable;
use App\Modules\Accounting\Models\VoucherDetail;
use App\Modules\Shareholding\Enums\SubscriptionStatus;
use App\Modules\Shareholding\Services\ShareSubscriptionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ShareSubscription extends Model implements VoucherSettleable
{
    use SoftDeletes;

    protected $table = 'shr_subscriptions';

    protected $fillable = [
        'number',
        'member_id',
        'share_terms_id',
        'date',
        'shares_count',
        'share_value',
        'entry_fee',
        'opening_paid',
        'shares_paid',
        'fee_paid',
        'status',
        'journal_entry_id',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'date'         => 'date',
            'shares_count' => 'integer',
            'share_value'  => 'decimal:2',
            'entry_fee'    => 'decimal:2',
            'opening_paid' => 'decimal:2',
            'shares_paid'  => 'decimal:2',
            'fee_paid'     => 'decimal:2',
            'status'       => SubscriptionStatus::class,
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function terms(): BelongsTo
    {
        return $this->belongsTo(ShareTerms::class, 'share_terms_id')->withTrashed();
    }

    public function movements(): HasMany
    {
        return $this->hasMany(ShareMovement::class, 'subscription_id');
    }

    public function voucherLines(): MorphMany
    {
        return $this->morphMany(VoucherDetail::class, 'reference');
    }

    public function sharesTotal(): float
    {
        return round($this->shares_count * (float) $this->share_value, 2);
    }

    public function sharesRemaining(): float
    {
        return round($this->sharesTotal() - (float) $this->shares_paid, 2);
    }

    public function feeRemaining(): float
    {
        return round((float) $this->entry_fee - (float) $this->fee_paid, 2);
    }

    public function refreshVoucherSettlement(): void
    {
        app(ShareSubscriptionService::class)->syncFromVouchers($this);
    }

    public function settlementLabel(): string
    {
        return "اشتراك أسهم {$this->number}";
    }
}
