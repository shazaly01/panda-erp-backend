<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * سجل نقل العضو بين الشرائح: من نقله ومتى ولماذا
 */
class SegmentTransfer extends Model
{
    protected $table = 'loy_segment_transfers';

    protected $fillable = ['member_id', 'from_segment_id', 'to_segment_id', 'reason', 'created_by'];

    protected function casts(): array
    {
        return [
            'member_id'       => 'integer',
            'from_segment_id' => 'integer',
            'to_segment_id'   => 'integer',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function fromSegment(): BelongsTo
    {
        return $this->belongsTo(Segment::class, 'from_segment_id')->withTrashed();
    }

    public function toSegment(): BelongsTo
    {
        return $this->belongsTo(Segment::class, 'to_segment_id')->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
