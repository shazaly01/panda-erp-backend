<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Console\Commands;

use App\Modules\Loyalty\Services\LevelService;
use App\Modules\Loyalty\Services\LiabilityService;
use App\Modules\Loyalty\Services\PointsLedger;
use Illuminate\Console\Command;
use Throwable;

class DailyLoyaltyCommand extends Command
{
    protected $signature = 'loyalty:daily';

    protected $description = 'مراجعة الولاء اليومية: إنهاء النقاط المنتهية، ومراجعة المستويات، وقيد التزام أمس (آمن للتكرار)';

    public function handle(PointsLedger $ledger, LevelService $levels, LiabilityService $liability): int
    {
        if (! config('loyalty.enabled')) {
            $this->warn('موديول الولاء مغلق.');

            return self::SUCCESS;
        }

        $failed = false;

        // كل خطوة مستقلة: قيد مرفوض لإقفال السنة لا يوقف مراجعة المستويات
        foreach ([
            'أعضاء انتهت لهم نقاط' => fn (): int => $ledger->expireDue(),
            'أعضاء تغيّر مستواهم'  => fn (): int => $levels->refreshAll(),
            'قيد التزام أمس'       => fn (): string => $liability->closeDay(now()->subDay())?->entry_number ?? 'لا فرق',
        ] as $label => $step) {
            try {
                $this->line("{$label}: {$step()}");
            } catch (Throwable $e) {
                report($e);
                $this->error("{$label}: {$e->getMessage()}");
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
