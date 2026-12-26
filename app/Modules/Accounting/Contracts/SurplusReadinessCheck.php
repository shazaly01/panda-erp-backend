<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Contracts;

use App\Modules\Accounting\Models\FiscalYear;

/**
 * فحص يمنع توزيع فائض السنة قبل اكتمال قيودها.
 * يسجله أي موديول يُثبت قيوداً نهاية السنة تحت الوسم TAG، فلا يعرف موديول التوزيع بوجوده.
 */
interface SurplusReadinessCheck
{
    public const TAG = 'accounting.surplus_readiness';

    /**
     * @return array<int, string> أسباب المنع، أو مصفوفة فارغة
     */
    public function blockers(FiscalYear $fiscalYear): array;
}
