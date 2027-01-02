<?php

declare(strict_types=1);

namespace App\Modules\Studies\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * إعدادات الدراسات: صف واحد يتحكم به صاحب النظام من الشاشة
 */
class StudySettings extends Model
{
    protected $table = 'std_settings';

    protected $fillable = ['whatsapp_phone', 'app_url', 'estimate_threshold_percent', 'disclaimer', 'commission_notice', 'updated_by'];

    protected function casts(): array
    {
        return ['estimate_threshold_percent' => 'decimal:2'];
    }

    /**
     * الصف الوحيد، ويُنشأ بالقيم الافتراضية إن لم يوجد
     */
    public static function current(): self
    {
        $settings = self::query()->first();

        if ($settings === null) {
            $settings = new self();
            $settings->forceFill([
                'id'                => 1,
                'disclaimer'        => 'الأرقام تقديرية للمساعدة على القرار، وليست وعداً بربح. راجع الأسعار في منطقتك قبل أن تدفع.',
                'commission_notice' => 'الدراسة مجانية. إذا اشتريت من مورد نوصلك به، نأخذ عمولتنا من المورد.',
            ])->save();
            $settings->refresh();
        }

        return $settings;
    }
}
