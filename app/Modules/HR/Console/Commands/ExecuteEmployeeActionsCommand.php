<?php

declare(strict_types=1);

namespace App\Modules\HR\Console\Commands;

use App\Modules\HR\Services\EmployeeActionService;
use Illuminate\Console\Command;

class ExecuteEmployeeActionsCommand extends Command
{
    protected $signature = 'hr:execute-employee-actions';

    protected $description = 'تنفيذ قرارات النقل والترقية وإنهاء الخدمة المعتمدة التي حان موعدها';

    public function handle(EmployeeActionService $service): int
    {
        $counts = $service->executeDue();

        $this->info("نُفذ: {$counts['executed']} | تعذر: {$counts['blocked']}");

        return self::SUCCESS;
    }
}
