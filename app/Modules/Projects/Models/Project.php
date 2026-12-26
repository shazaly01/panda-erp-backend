<?php

declare(strict_types=1);

namespace App\Modules\Projects\Models;

use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Projects\Enums\FundingType;
use App\Modules\Projects\Enums\ProjectStatus;
use App\Modules\Projects\Enums\SettlementStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * بطاقة مشروع فوق مركز تكلفة قائم: الاسم والكود والأرقام كلها من مركز التكلفة
 */
class Project extends Model
{
    use SoftDeletes;

    protected $table = 'prj_projects';

    protected $fillable = [
        'cost_center_id',
        'status',
        'funding_type',
        'supervisors_percent',
        'opening_loss',
        'start_date',
        'end_date',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'cost_center_id'      => 'integer',
            'status'              => ProjectStatus::class,
            'funding_type'        => FundingType::class,
            'supervisors_percent' => 'decimal:2',
            'opening_loss'        => 'decimal:2',
            'start_date'          => 'date',
            'end_date'            => 'date',
        ];
    }

    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class)->withTrashed();
    }

    public function supervisors(): HasMany
    {
        return $this->hasMany(ProjectSupervisor::class)->orderBy('id');
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(ProjectSettlement::class);
    }

    public function approvedSettlements(): HasMany
    {
        return $this->settlements()->where('status', SettlementStatus::Approved->value);
    }
}
