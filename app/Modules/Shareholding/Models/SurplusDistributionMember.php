<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SurplusDistributionMember extends Model
{
    protected $table = 'shr_distribution_members';

    protected $fillable = ['distribution_id', 'member_id', 'shares_at_end', 'share_months', 'amount'];

    protected function casts(): array
    {
        return [
            'shares_at_end' => 'integer',
            'share_months'  => 'integer',
            'amount'        => 'decimal:2',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function distribution(): BelongsTo
    {
        return $this->belongsTo(SurplusDistribution::class, 'distribution_id');
    }
}
