<?php

declare(strict_types=1);

namespace App\Modules\Sales\Models;

use App\Models\User;
use App\Modules\Accounting\Models\BankAccount;
use App\Modules\Accounting\Models\Box;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Core\Models\Partner;
use App\Modules\Inventory\Models\PriceList;
use App\Modules\Inventory\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class PosTerminal extends Model
{
    use HasFactory, SoftDeletes;

    public const UI_MODE_RETAIL_BARCODE = 'retail_barcode';

    public const UI_MODE_TOUCH_MENU = 'touch_menu';

    public const UI_MODES = [
        self::UI_MODE_RETAIL_BARCODE,
        self::UI_MODE_TOUCH_MENU,
    ];

    protected $table = 'pos_terminals';

    protected $fillable = [
        'code',
        'name',
        'branch_id',
        'warehouse_id',
        'cost_center_id',
        'price_list_id',
        'box_id',
        'bank_account_id',
        'default_partner_id',
        'ui_mode',
        'allowed_category_ids',
        'allowed_user_ids',
        'settings',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'branch_id' => 'integer',
        'warehouse_id' => 'integer',
        'cost_center_id' => 'integer',
        'price_list_id' => 'integer',
        'box_id' => 'integer',
        'bank_account_id' => 'integer',
        'default_partner_id' => 'integer',
        'allowed_category_ids' => 'array',
        'allowed_user_ids' => 'array',
        'settings' => 'array',
        'is_active' => 'boolean',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    // ============================================
    // النطاقات (Scopes)
    // ============================================

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    // ============================================
    // الدوال المساعدة (Helpers)
    // ============================================

    /**
     * التحقق من صلاحية المستخدم لفتح وردية على نقطة البيع هذه
     * (عند ترك allowed_user_ids فارغاً تكون النقطة متاحة لجميع مستخدمي الكاشير)
     */
    public function isUserAllowed(int $userId): bool
    {
        $allowedUsers = $this->allowed_user_ids;

        if (! is_array($allowedUsers) || $allowedUsers === []) {
            return true;
        }

        return in_array($userId, array_map('intval', $allowedUsers), true);
    }

    /**
     * إرجاع معرفات التصنيفات المسموحة بشكل منقّى، أو null للسماح بكل الأصناف القابلة للبيع
     *
     * @return array<int, int>|null
     */
    public function getNormalizedAllowedCategoryIds(): ?array
    {
        $categories = $this->allowed_category_ids;

        if (! is_array($categories) || $categories === []) {
            return null;
        }

        $normalized = array_values(array_unique(array_filter(
            array_map('intval', $categories),
            static fn (int $id): bool => $id > 0
        )));

        return $normalized !== [] ? $normalized : null;
    }

    /**
     * إرجاع الإعدادات الفعلية للواجهة بدمج القيم الافتراضية لـ ui_mode مع التخصيصات المحفوظة
     *
     * @return array<string, mixed>
     */
    public function getEffectiveSettings(): array
    {
        $isTouchMenu = $this->ui_mode === self::UI_MODE_TOUCH_MENU;

        $defaults = [
            'enable_order_types' => $isTouchMenu,
            'enable_tables' => $isTouchMenu,
            'enable_service_charge' => $isTouchMenu,
            'enable_delivery_fee' => $isTouchMenu,
            'enable_quick_items' => ! $isTouchMenu,
            'auto_print_receipt' => true,
        ];

        $custom = is_array($this->settings) ? $this->settings : [];

        return array_merge($defaults, $custom);
    }

    // ============================================
    // العلاقات (Relationships)
    // ============================================

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class, 'cost_center_id');
    }

    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class, 'price_list_id');
    }

    public function box(): BelongsTo
    {
        return $this->belongsTo(Box::class, 'box_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function defaultPartner(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'default_partner_id');
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(PosShift::class, 'pos_terminal_id');
    }

    public function openShifts(): HasMany
    {
        return $this->hasMany(PosShift::class, 'pos_terminal_id')
            ->where('status', 'open')
            ->latest('id');
    }

    public function openShift(): HasOne
    {
        return $this->hasOne(PosShift::class, 'pos_terminal_id')
            ->where('status', 'open')
            ->latest('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}