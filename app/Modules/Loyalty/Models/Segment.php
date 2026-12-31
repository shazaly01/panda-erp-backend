<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * شريحة عملاء (اهتمام). لكل عضو شريحة واحدة، ولا تتغير إلا بإجراء نقل بسبب
 */
class Segment extends Model
{
    use SoftDeletes;

    protected $table = 'loy_segments';

    protected $fillable = ['name', 'color', 'sort_order', 'is_active', 'notes', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_active'  => 'boolean',
        ];
    }

    public function members(): HasMany
    {
        return $this->hasMany(Member::class, 'segment_id');
    }

    public function offers(): BelongsToMany
    {
        return $this->belongsToMany(Offer::class, 'loy_offer_segments', 'segment_id', 'offer_id');
    }
}
