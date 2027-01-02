<?php

declare(strict_types=1);

namespace App\Modules\Studies\Models;

use App\Modules\Core\Models\Partner;
use App\Modules\Studies\Enums\Fulfilment;
use App\Modules\Studies\Enums\LeadStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * طلب «عايز أبدأ» من التطبيق. رقم الطلب هو id
 */
class Lead extends Model
{
    use SoftDeletes;

    protected $table = 'std_leads';

    protected $fillable = [
        'uuid',
        'study_id',
        'size_id',
        'size_name',
        'region_id',
        'name',
        'phone',
        'materials',
        'status',
        'fulfilment',
        'supplier_id',
        'deal_amount',
        'commission_amount',
        'staff_notes',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'study_id'          => 'integer',
            'size_id'           => 'integer',
            'region_id'         => 'integer',
            'supplier_id'       => 'integer',
            'status'            => LeadStatus::class,
            'fulfilment'        => Fulfilment::class,
            'deal_amount'       => 'decimal:2',
            'commission_amount' => 'decimal:2',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class)->withTrashed();
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class)->withTrashed();
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'supplier_id')->withTrashed();
    }
}
