<?php

declare(strict_types=1);

namespace App\Modules\Projects\Models;

use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Projects\Enums\SettlementStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * نصيب مشرفي المشروع من ربح سنة مالية
 */
class ProjectSettlement extends Model
{
    protected $table = 'prj_settlements';

    protected $fillable = [
        'project_id',
        'fiscal_year_id',
        'status',
        'profit',
        'prior_adjustments',
        'prior_adjustment_details',
        'loss_brought_forward',
        'base_amount',
        'supervisors_percent',
        'supervisors_amount',
        'loss_carried_forward',
        'journal_entry_id',
        'reversal_entry_id',
        'approved_by',
        'approved_at',
        'cancel_reason',
    ];

    protected function casts(): array
    {
        return [
            'project_id'               => 'integer',
            'fiscal_year_id'           => 'integer',
            'status'                   => SettlementStatus::class,
            'profit'                   => 'decimal:2',
            'prior_adjustments'        => 'decimal:2',
            'prior_adjustment_details' => 'array',
            'loss_brought_forward'     => 'decimal:2',
            'base_amount'              => 'decimal:2',
            'supervisors_percent'      => 'decimal:2',
            'supervisors_amount'       => 'decimal:2',
            'loss_carried_forward'     => 'decimal:2',
            'approved_at'              => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class)->withTrashed();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ProjectSettlementLine::class, 'settlement_id')->orderBy('id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
