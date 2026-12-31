<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Models;

use App\Models\User;
use App\Modules\Core\Models\Partner;
use App\Modules\Core\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * عضوية عميل في برنامج الولاء. الهاتف هويتها: هاتف واحد لعضوية واحدة في شريحة واحدة
 */
class Member extends Model
{
    use SoftDeletes;

    protected $table = 'loy_members';

    protected $fillable = [
        'member_number',
        'partner_id',
        'phone',
        'segment_id',
        'level_id',
        'joined_at',
        'first_purchase_at',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'partner_id'        => 'integer',
            'segment_id'        => 'integer',
            'level_id'          => 'integer',
            'joined_at'         => 'datetime',
            'first_purchase_at' => 'datetime',
            'is_active'         => 'boolean',
        ];
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class)->withTrashed();
    }

    public function segment(): BelongsTo
    {
        return $this->belongsTo(Segment::class)->withTrashed();
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class)->withTrashed();
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(SegmentTransfer::class, 'member_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(PointMovement::class, 'member_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(LoyaltyInvoice::class, 'member_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** الهاتف كما يعرفه العميل (09...) */
    public function localPhone(): string
    {
        return PhoneNumber::toLocal($this->phone, (string) config('loyalty.country_code'));
    }

    /** عميل محتمل ما دام لم يشترِ بعد */
    public function isPotential(): bool
    {
        return $this->first_purchase_at === null;
    }
}
