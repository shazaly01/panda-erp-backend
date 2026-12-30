<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Models;

use App\Modules\Inventory\Models\Category;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductUnit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KitchenSectionItem extends Model
{
    /** تصنيف أو صنف يحضّره القسم، فتُخصم وصفته منه عند البيع */
    public const ROLE_SELL = 'sell';

    /** مادة مهمة لا يتم التسليم دون جردها */
    public const ROLE_COUNT = 'count';

    protected $table = 'kit_section_items';

    protected $fillable = [
        'section_id',
        'role',
        'category_id',
        'product_id',
        'product_unit_id',
    ];

    protected function casts(): array
    {
        return [
            'section_id'      => 'integer',
            'category_id'     => 'integer',
            'product_id'      => 'integer',
            'product_unit_id' => 'integer',
        ];
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(KitchenSection::class, 'section_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class);
    }
}
