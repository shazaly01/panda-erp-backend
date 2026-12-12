<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Models;

use App\Enums\DocumentType;
use App\Models\Document;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use HasFactory, SoftDeletes;

    public const TYPE_STORABLE = 'storable';

    public const TYPE_RAW_MATERIAL = 'raw_material';

    public const TYPE_COMPOSITE = 'composite';

    public const TYPE_SERVICE = 'service';

    public const TYPES = [
        self::TYPE_STORABLE,
        self::TYPE_RAW_MATERIAL,
        self::TYPE_COMPOSITE,
        self::TYPE_SERVICE,
    ];

    public const POLICY_DIRECT_DEDUCTION = 'direct_deduction';

    public const POLICY_AUTO_DEDUCT_BOM = 'auto_deduct_bom_on_sale';

    public const POLICY_PRODUCTION_ORDER = 'production_order_required';

    public const POLICY_NO_STOCK_DEDUCTION = 'no_stock_deduction';

    public const INVENTORY_POLICIES = [
        self::POLICY_DIRECT_DEDUCTION,
        self::POLICY_AUTO_DEDUCT_BOM,
        self::POLICY_PRODUCTION_ORDER,
        self::POLICY_NO_STOCK_DEDUCTION,
    ];

    protected $table = 'inventory_products';

    protected $fillable = [
        'category_id',
        'name',
        'aliases',
        'sku',
        'description',
        'type',
        'inventory_policy',
        'tracking_type',
        'valuation_method',
        'cost_price',
        'is_active',
        'can_be_sold',
        'can_be_purchased',
    ];

    protected $casts = [
        'category_id' => 'integer',
        'cost_price' => 'decimal:4',
        'is_active' => 'boolean',
        'can_be_sold' => 'boolean',
        'can_be_purchased' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /**
     * نطاق الأصناف المتاحة للبيع المباشر
     */
    public function scopeSellable(Builder $query): Builder
    {
        return $query->where('can_be_sold', true);
    }

    /**
     * نطاق الأصناف المتاحة للشراء من الموردين
     */
    public function scopePurchasable(Builder $query): Builder
    {
        return $query->where('can_be_purchased', true);
    }

    /**
     * السياسة المخزنية الفعلية للصنف (المصدر الوحيد للحقيقة عبر المبيعات والمرتجعات والمحاسبة والـ POS)
     */
    public function effectiveInventoryPolicy(): string
    {
        if ($this->type === self::TYPE_SERVICE) {
            return self::POLICY_NO_STOCK_DEDUCTION;
        }

        $policy = (string) ($this->inventory_policy ?? '');
        if (in_array($policy, self::INVENTORY_POLICIES, true)) {
            return $policy;
        }

        return self::POLICY_DIRECT_DEDUCTION;
    }

    /**
     * هل يتخطى الصنف التتبع والخصم المخزني بالكامل (خدمات أو وجبات تحضير عند الطلب بدون وصفة)
     */
    public function skipsStockTracking(): bool
    {
        return $this->effectiveInventoryPolicy() === self::POLICY_NO_STOCK_DEDUCTION;
    }

    /**
     * هل يخصم الصنف مكونات وصفته (BOM) تلقائياً عند البيع بدلاً من خصم رصيده الذاتي
     */
    public function deductsBomOnSale(): bool
    {
        return $this->effectiveInventoryPolicy() === self::POLICY_AUTO_DEDUCT_BOM;
    }

    /**
     * هل يخصم الصنف مباشرة من رصيده المخزني الذاتي عند البيع (تجاري مخزني أو منتج مُصنَّع مسبقاً بأمر إنتاج)
     */
    public function deductsOwnStock(): bool
    {
        return in_array(
            $this->effectiveInventoryPolicy(),
            [self::POLICY_DIRECT_DEDUCTION, self::POLICY_PRODUCTION_ORDER],
            true
        );
    }

    /**
     * العلاقة مع التصنيف
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    /**
     * الوحدات المربوطة بالمنتج مع معاملات التحويل
     */
    public function units(): HasMany
    {
        return $this->hasMany(ProductUnit::class, 'product_id');
    }

    /**
     * أكواد الباركود الخاصة بالمنتج
     */
    public function barcodes(): HasMany
    {
        return $this->hasMany(ProductBarcode::class, 'product_id');
    }

    /**
     * أسعار المنتج في قوائم الأسعار المختلفة
     */
    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class, 'product_id');
    }

    /**
     * الأرصدة الحالية للمنتج عبر المخازن
     */
    public function stocks(): HasMany
    {
        return $this->hasMany(ProductStock::class, 'product_id');
    }

    /**
     * سجل الحركات المخزنية للمنتج
     */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'product_id');
    }

    /**
     * قوائم المكونات (BOM) التي يُنتج منها هذا المنتج
     */
    public function boms(): HasMany
    {
        return $this->hasMany(Bom::class, 'product_id');
    }

    /**
     * استهلاكات هذا المنتج كمادة خام داخل قوائم المكونات
     */
    public function bomUsage(): HasMany
    {
        return $this->hasMany(BomItem::class, 'raw_material_id');
    }

    /**
     * قواعد إعادة الطلب المعرفة لهذا المنتج
     */
    public function reorderRules(): HasMany
    {
        return $this->hasMany(ReorderRule::class, 'product_id');
    }

    /**
     * التشغيلات والدفعات المسجلة لهذا المنتج
     */
    public function batches(): HasMany
    {
        return $this->hasMany(StockBatch::class, 'product_id');
    }

    /**
     * الأرقام التسلسلية المربوطة بهذا المنتج
     */
    public function serials(): HasMany
    {
        return $this->hasMany(StockSerial::class, 'product_id');
    }

    /**
     * جميع المستندات والصور المؤرشفة لهذا المنتج
     */
    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    /**
     * الصورة الرئيسية المعتمدة للمنتج
     */
    public function image(): MorphOne
    {
        return $this->morphOne(Document::class, 'documentable')
            ->where('document_type', DocumentType::PRODUCT_IMAGE->value)
            ->latest('id');
    }
}