<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Models;

use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Shareholding\Enums\DistributionStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SurplusDistribution extends Model
{
    use SoftDeletes;

    protected $table = 'shr_distributions';

    protected $fillable = [
        'number',
        'fiscal_year_id',
        'policy_id',
        'status',
        'net_profit',
        'prior_adjustments',
        'prior_adjustment_details',
        'deficit_brought_forward',
        'surplus',
        'members_amount',
        'total_share_months',
        'deficit_carried_forward',
        'decision_ref',
        'decision_date',
        'entry_date',
        'journal_entry_id',
        'reversal_entry_id',
        'approved_by',
        'approved_at',
        'cancel_reason',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'status'                   => DistributionStatus::class,
            'fiscal_year_id'           => 'integer',
            'policy_id'                => 'integer',
            'prior_adjustment_details' => 'array',
            'net_profit'               => 'decimal:2',
            'prior_adjustments'        => 'decimal:2',
            'deficit_brought_forward'  => 'decimal:2',
            'surplus'                  => 'decimal:2',
            'members_amount'           => 'decimal:2',
            'total_share_months'       => 'integer',
            'deficit_carried_forward'  => 'decimal:2',
            'decision_date'            => 'date',
            'entry_date'               => 'date',
            'approved_at'              => 'datetime',
        ];
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('status'), DistributionStatus::Approved->value);
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class)->withTrashed();
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(SurplusPolicy::class, 'policy_id')->withTrashed();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SurplusDistributionLine::class, 'distribution_id')->orderBy('sort_order')->orderBy('id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(SurplusDistributionMember::class, 'distribution_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
