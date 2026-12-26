<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SurplusPolicy extends Model
{
    use SoftDeletes;

    protected $table = 'shr_surplus_policies';

    protected $fillable = [
        'name',
        'effective_from',
        'decision_ref',
        'decision_date',
        'members_percent',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'effective_from'  => 'date',
            'decision_date'   => 'date',
            'members_percent' => 'decimal:2',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SurplusPolicyLine::class, 'policy_id')->orderBy('sort_order')->orderBy('id');
    }

    public function distributions(): HasMany
    {
        return $this->hasMany(SurplusDistribution::class, 'policy_id');
    }

    public static function effectiveOn(string $date): ?self
    {
        return static::query()
            ->whereDate('effective_from', '<=', $date)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }
}
