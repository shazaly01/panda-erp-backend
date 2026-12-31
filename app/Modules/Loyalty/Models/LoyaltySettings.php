<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Models;

use App\Models\User;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Loyalty\Enums\ApprovalMode;
use App\Modules\Loyalty\Enums\LevelBasis;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * إعدادات الولاء: صف واحد يتحكم به العميل من الشاشة
 */
class LoyaltySettings extends Model
{
    protected $table = 'loy_settings';

    protected $fillable = [
        'points_enabled',
        'earn_amount',
        'earn_points',
        'point_value',
        'earn_on_credit',
        'daily_earning_invoices',
        'expiry_months',
        'max_redeem_percent',
        'min_redeem_points',
        'approval_mode',
        'approval_above',
        'level_basis',
        'level_period_months',
        'transfer_min_days',
        'cost_center_id',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'points_enabled'         => 'boolean',
            'earn_amount'            => 'decimal:2',
            'earn_points'            => 'decimal:4',
            'point_value'            => 'decimal:4',
            'earn_on_credit'         => 'boolean',
            'daily_earning_invoices' => 'integer',
            'expiry_months'          => 'integer',
            'max_redeem_percent'     => 'decimal:2',
            'min_redeem_points'      => 'decimal:4',
            'approval_mode'          => ApprovalMode::class,
            'approval_above'         => 'decimal:2',
            'level_basis'            => LevelBasis::class,
            'level_period_months'    => 'integer',
            'transfer_min_days'      => 'integer',
            'cost_center_id'         => 'integer',
        ];
    }

    /**
     * الصف الوحيد، ويُنشأ بالقيم الافتراضية إن لم يوجد
     */
    public static function current(): self
    {
        $settings = self::query()->first();

        if ($settings === null) {
            $settings = new self();
            $settings->forceFill(['id' => 1])->save();
            $settings->refresh();
        }

        return $settings;
    }

    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class);
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * ما يمكن دفعه بهذه النقاط، مقرّباً إلى أسفل حتى لا يُعرض على العميل أكثر مما يملك.
     * $pointValue لفاتورة سابقة تُعدّل: قيمة النقطة وقت بيعها
     */
    public function worth(float $points, ?float $pointValue = null): float
    {
        return floor(round(max(0.0, $points) * ($pointValue ?? (float) $this->point_value) * 100, 4)) / 100;
    }

    /**
     * قيمة ما يعود على العميل من كل 100 مشتريات، ليرى المدير أثر النسبة قبل حفظها
     */
    public function returnPercent(): float
    {
        $earnAmount = (float) $this->earn_amount;

        return $earnAmount > 0
            ? round((float) $this->earn_points * (float) $this->point_value / $earnAmount * 100, 4)
            : 0.0;
    }
}
