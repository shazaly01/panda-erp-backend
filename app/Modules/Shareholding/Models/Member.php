<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Models;

use App\Modules\Core\Models\Partner;
use App\Modules\HR\Models\Employee;
use App\Modules\Shareholding\Enums\MemberStatus;
use App\Modules\Shareholding\Enums\SubscriptionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Member extends Model
{
    use SoftDeletes;

    public const TYPE_PERSON = 'person';
    public const TYPE_INSTITUTION = 'institution';

    protected $table = 'shr_members';

    protected $fillable = [
        'member_number',
        'type',
        'name',
        'national_id',
        'phone',
        'email',
        'address',
        'is_founder',
        'status',
        'joined_at',
        'left_at',
        'acceptance_ref',
        'acceptance_date',
        'employee_id',
        'partner_id',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_founder'      => 'boolean',
            'status'          => MemberStatus::class,
            'joined_at'       => 'date',
            'left_at'         => 'date',
            'acceptance_date' => 'date',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(ShareSubscription::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(ShareMovement::class);
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(ShareCertificate::class);
    }

    public function requests(): HasMany
    {
        return $this->hasMany(MemberRequest::class);
    }

    public function sharesBalance(): int
    {
        return (int) $this->movements()->sum('shares');
    }

    /**
     * رسوم الدخول على العضو الجديد فقط، ومن خرج ثم عاد يُعامل كجديد
     */
    public function owesEntryFee(): bool
    {
        if ($this->status === MemberStatus::Active) {
            return false;
        }

        return ! $this->subscriptions()
            ->where('status', '!=', SubscriptionStatus::Cancelled->value)
            ->when($this->left_at, fn ($q) => $q->whereDate('date', '>=', $this->left_at->toDateString()))
            ->exists();
    }
}
