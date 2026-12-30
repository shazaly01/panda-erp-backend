<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * إعداد تقييم الأداء للمنشأة (صف واحد). قبل حفظه أول مرة لا يعمل التقييم.
 */
class AppraisalPolicy extends Model
{
    use SoftDeletes;

    protected $table = 'hr_appraisal_policies';

    public const FREQUENCY_DAILY = 'daily';
    public const FREQUENCY_MONTHLY = 'monthly';

    protected $fillable = [
        'supervisor_weight',
        'system_weight',
        'manager_weight',
        'supervisor_frequency',
        'manager_points',
        'uses_attendance',
        'uses_penalties',
        'late_deduction',
        'absence_deduction',
        'warning_deduction',
        'penalty_deduction',
        'updated_by',
    ];

    // القيم المقترحة التي تظهر في صفحة الإعداد قبل أول حفظ
    protected $attributes = [
        'supervisor_weight'    => 40,
        'system_weight'        => 40,
        'manager_weight'       => 20,
        'supervisor_frequency' => self::FREQUENCY_DAILY,
        'manager_points'       => '["جودة العمل","الالتزام والتعاون"]',
        'uses_attendance'      => true,
        'uses_penalties'       => true,
        'late_deduction'       => 1,
        'absence_deduction'    => 4,
        'warning_deduction'    => 2,
        'penalty_deduction'    => 6,
    ];

    protected $casts = [
        'supervisor_weight' => 'integer',
        'system_weight'     => 'integer',
        'manager_weight'    => 'integer',
        'manager_points'    => 'array',
        'uses_attendance'   => 'boolean',
        'uses_penalties'    => 'boolean',
        'late_deduction'    => 'float',
        'absence_deduction' => 'float',
        'warning_deduction' => 'float',
        'penalty_deduction' => 'float',
    ];

    /**
     * الإعداد المحفوظ، أو المقترح إن لم يُحفظ بعد
     */
    public static function current(): self
    {
        return static::query()->first() ?? new static();
    }

    public function ratesDaily(): bool
    {
        return $this->supervisor_weight > 0 && $this->supervisor_frequency === self::FREQUENCY_DAILY;
    }

    public function supervisorRatesMonthly(): bool
    {
        return $this->supervisor_weight > 0 && $this->supervisor_frequency === self::FREQUENCY_MONTHLY;
    }

    /**
     * هل تعتمد المنشأة على سجل الحضور في التقييم؟
     */
    public function tracksAttendance(): bool
    {
        return $this->system_weight > 0 && $this->uses_attendance;
    }
}
