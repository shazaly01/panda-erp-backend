<?php

declare(strict_types=1);

namespace App\Modules\Studies\Console\Commands;

use App\Modules\Studies\Services\BroadcastService;
use App\Modules\Studies\Services\StudiesPushService;
use Illuminate\Console\Command;

class SendStudyNotificationsCommand extends Command
{
    protected $signature = 'studies:send-notifications';

    protected $description = 'إرسال إشعارات تطبيق الدراسات المنتظرة';

    public function handle(StudiesPushService $push, BroadcastService $broadcasts): int
    {
        if (! config('studies.enabled') || ! $push->isConfigured()) {
            $this->info('إشعارات تطبيق الدراسات غير مفعّلة.');

            return self::SUCCESS;
        }

        $this->info('أُرسل ' . $broadcasts->dispatchQueued() . ' إشعار.');

        return self::SUCCESS;
    }
}
