<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use App\Models\Document;
use App\Models\User;
use App\Modules\HR\Enums\CustodyCondition;
use App\Modules\HR\Enums\CustodyLogAction;
use App\Modules\Inventory\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class CustodyLog extends Model
{
    protected $table = 'hr_custody_logs';

    protected $fillable = [
        'custody_id',
        'action',
        'quantity',
        'from_employee_id',
        'to_employee_id',
        'warehouse_id',
        'action_date',
        'condition',
        'notes',
        'performed_by',
    ];

    protected $casts = [
        'custody_id' => 'integer',
        'action' => CustodyLogAction::class,
        'quantity' => 'integer',
        'from_employee_id' => 'integer',
        'to_employee_id' => 'integer',
        'warehouse_id' => 'integer',
        'action_date' => 'date',
        'condition' => CustodyCondition::class,
        'performed_by' => 'integer',
    ];

    public function custody(): BelongsTo
    {
        return $this->belongsTo(Custody::class, 'custody_id');
    }

    public function fromEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'from_employee_id');
    }

    public function toEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'to_employee_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function performer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }
}
