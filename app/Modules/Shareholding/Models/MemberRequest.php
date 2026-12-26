<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Models;

use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Shareholding\Enums\RequestStatus;
use App\Modules\Shareholding\Enums\RequestType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * طلب تنازل عن أسهم أو إنهاء عضوية (استقالة، وفاة، فصل)
 */
class MemberRequest extends Model
{
    use SoftDeletes;

    protected $table = 'shr_requests';

    protected $fillable = [
        'number',
        'type',
        'member_id',
        'to_member_id',
        'shares_count',
        'request_date',
        'reason',
        'status',
        'decision_due_date',
        'decision_ref',
        'decision_date',
        'decision_notes',
        'decided_by',
        'effective_date',
        'paid_value',
        'settlement_amount',
        'settlement_due_date',
        'journal_entry_id',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'type'                => RequestType::class,
            'status'              => RequestStatus::class,
            'shares_count'        => 'integer',
            'request_date'        => 'date',
            'decision_due_date'   => 'date',
            'decision_date'       => 'date',
            'effective_date'      => 'date',
            'settlement_due_date' => 'date',
            'paid_value'          => 'decimal:2',
            'settlement_amount'   => 'decimal:2',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function toMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'to_member_id')->withTrashed();
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
