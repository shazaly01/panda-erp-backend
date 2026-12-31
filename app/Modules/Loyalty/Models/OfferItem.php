<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Models;

use App\Modules\Inventory\Models\Category;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Loyalty\Enums\OfferItemRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * سطر في العرض: صنف، أو تصنيف بما تحته، أو كل الأصناف (بلا صنف ولا تصنيف)
 */
class OfferItem extends Model
{
    protected $table = 'loy_offer_items';

    protected $fillable = ['offer_id', 'role', 'product_id', 'category_id', 'product_unit_id', 'quantity'];

    protected function casts(): array
    {
        return [
            'role'            => OfferItemRole::class,
            'product_id'      => 'integer',
            'category_id'     => 'integer',
            'product_unit_id' => 'integer',
            'quantity'        => 'decimal:4',
        ];
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class)->withTrashed();
    }

    public function productUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class)->withTrashed();
    }

    /** معامل تحويل وحدة السطر إلى الأساسية، و1 إن لم تُحدد وحدة */
    public function factor(): float
    {
        $factor = (float) ($this->product_unit_id !== null ? $this->productUnit?->conversion_factor : 1);

        return $factor > 0 ? $factor : 1.0;
    }

    public function baseQuantity(): float
    {
        return (float) $this->quantity * $this->factor();
    }

    /** الاسم كما يفهمه الكاشير: صنف ووحدته، أو تصنيف، أو أي صنف */
    public function title(): string
    {
        return match (true) {
            $this->product_id !== null  => $this->product?->name . ($this->product_unit_id !== null ? " ({$this->productUnit?->unit?->name})" : ''),
            $this->category_id !== null => "أصناف {$this->category?->name}",
            default                     => 'أي صنف',
        };
    }
}
