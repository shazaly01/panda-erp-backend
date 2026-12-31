<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * مستوى العضو (برونزي، فضي، ذهبي): يُبلغ بالمشتريات أو الزيارات ويضاعف النقاط
 */
class Level extends Model
{
    use SoftDeletes;

    protected $table = 'loy_levels';

    protected $fillable = ['name', 'color', 'threshold', 'multiplier', 'is_active', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return [
            'threshold'  => 'decimal:2',
            'multiplier' => 'decimal:2',
            'is_active'  => 'boolean',
        ];
    }

    public function members(): HasMany
    {
        return $this->hasMany(Member::class, 'level_id');
    }
}
