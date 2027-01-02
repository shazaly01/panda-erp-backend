<?php

declare(strict_types=1);

namespace App\Modules\Studies\Models;

use App\Modules\Studies\Enums\ItemSection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class StudyItem extends Model
{
    public $timestamps = false;

    protected $table = 'std_study_items';

    protected $fillable = ['study_id', 'item_id', 'section', 'step_id', 'upfront_percent', 'note', 'sort_order'];

    protected function casts(): array
    {
        return [
            'item_id'         => 'integer',
            'step_id'         => 'integer',
            'section'         => ItemSection::class,
            'upfront_percent' => 'decimal:2',
            'sort_order'      => 'integer',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class)->withTrashed();
    }

    /** الكمية لكل حجم */
    public function sizes(): BelongsToMany
    {
        return $this->belongsToMany(StudySize::class, 'std_study_quantities', 'study_item_id', 'size_id')->withPivot('quantity');
    }

    public function quantityFor(int $sizeId): ?float
    {
        $size = $this->sizes->firstWhere('id', $sizeId);

        return $size ? (float) $size->pivot->quantity : null;
    }
}
