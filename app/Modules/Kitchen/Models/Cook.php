<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Models;

use App\Modules\HR\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Cook extends Model
{
    use SoftDeletes;

    protected $table = 'kit_cooks';

    protected $fillable = [
        'name',
        'section_id',
        'employee_id',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'section_id'  => 'integer',
            'employee_id' => 'integer',
            'is_active'   => 'boolean',
        ];
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(KitchenSection::class, 'section_id')->withTrashed();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(KitchenShift::class, 'cook_id');
    }

    public function openShift(): HasOne
    {
        return $this->hasOne(KitchenShift::class, 'cook_id')->whereNull('closed_at');
    }
}
