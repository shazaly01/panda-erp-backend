<?php

declare(strict_types=1);

namespace App\Modules\Studies\Models;

use App\Modules\Core\Models\Partner;
use App\Modules\Studies\Enums\PriceStatus;
use App\Modules\Studies\Enums\PriceType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * سعر في تاريخه. السعر الجديد سطر جديد، ولا يُعدَّل القديم
 */
class Price extends Model
{
    use SoftDeletes;

    protected $table = 'std_prices';

    protected $fillable = ['item_id', 'region_id', 'type', 'status', 'price', 'price_date', 'supplier_id', 'note', 'created_by'];

    protected function casts(): array
    {
        return [
            'item_id'     => 'integer',
            'region_id'   => 'integer',
            'supplier_id' => 'integer',
            'type'        => PriceType::class,
            'status'      => PriceStatus::class,
            'price'       => 'decimal:2',
            'price_date'  => 'date',
        ];
    }

    /**
     * أحدث سعر لكل بند ونوع وولاية
     */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereNotExists(fn ($newer) => $newer
            ->selectRaw('1')
            ->from('std_prices as newer')
            ->whereNull('newer.deleted_at')
            ->whereColumn('newer.item_id', 'std_prices.item_id')
            ->whereColumn('newer.type', 'std_prices.type')
            ->whereRaw('newer.region_id <=> std_prices.region_id')
            ->where(fn ($q) => $q
                ->whereColumn('newer.price_date', '>', 'std_prices.price_date')
                ->orWhere(fn ($same) => $same
                    ->whereColumn('newer.price_date', 'std_prices.price_date')
                    ->whereColumn('newer.id', '>', 'std_prices.id'))));
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class)->withTrashed();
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
