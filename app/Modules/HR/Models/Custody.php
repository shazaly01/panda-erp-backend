<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use App\Models\Document;
use App\Models\User;
use App\Modules\HR\Enums\CustodySourceType;
use App\Modules\HR\Enums\CustodyStatus;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Inventory\Models\StockSerial;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Purchasing\Models\PurchaseIssue;
use App\Modules\Purchasing\Models\PurchaseIssueItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Custody extends Model
{
    use SoftDeletes;

    protected $table = 'hr_custodies';

    protected $fillable = [
        'code',
        'category_id',
        'item_name',
        'brand',
        'model',
        'reference_number',
        'quantity',
        'purchase_date',
        'estimated_value',
        'source_type',
        'purchase_issue_id',
        'purchase_issue_item_id',
        'warehouse_id',
        'product_id',
        'product_unit_id',
        'stock_serial_id',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'category_id' => 'integer',
        'quantity' => 'integer',
        'purchase_date' => 'date',
        'estimated_value' => 'decimal:2',
        'source_type' => CustodySourceType::class,
        'purchase_issue_id' => 'integer',
        'purchase_issue_item_id' => 'integer',
        'warehouse_id' => 'integer',
        'product_id' => 'integer',
        'product_unit_id' => 'integer',
        'stock_serial_id' => 'integer',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(CustodyCategory::class, 'category_id');
    }

    /**
     * أين توجد كمية العهدة الآن. الحالة والموظف يُقرآن من هنا فقط
     */
    public function holdings(): HasMany
    {
        return $this->hasMany(CustodyHolding::class, 'custody_id')->orderBy('id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(CustodyLog::class, 'custody_id')->orderByDesc('action_date')->orderByDesc('id');
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    public function purchaseIssue(): BelongsTo
    {
        return $this->belongsTo(PurchaseIssue::class, 'purchase_issue_id');
    }

    public function purchaseIssueItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseIssueItem::class, 'purchase_issue_item_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function productUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'product_unit_id');
    }

    public function stockSerial(): BelongsTo
    {
        return $this->belongsTo(StockSerial::class, 'stock_serial_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeAssignedTo(Builder $query, int $employeeId): Builder
    {
        return $query->whereHas('holdings', fn (Builder $holding) => $holding
            ->where('employee_id', $employeeId)
            ->where('status', CustodyStatus::Assigned->value));
    }

    /**
     * القطعة التي لها رقم تسلسلي أو لوحة تبقى قطعة واحدة في سجلها
     */
    public function isSinglePiece(): bool
    {
        return filled($this->reference_number) || $this->stock_serial_id !== null;
    }

    public function canReturnToWarehouse(): bool
    {
        return $this->source_type === CustodySourceType::PurchaseIssue
            && $this->product_id !== null
            && $this->product_unit_id !== null;
    }
}
