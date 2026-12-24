<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Console\Commands;

use App\Modules\Clinic\Services\FirebaseMessagingService;
use App\Modules\Clinic\Services\PatientNotificationService;
use Illuminate\Console\Command;

class SendPatientNotificationsCommand extends Command
{
    protected $signature = 'clinic:send-patient-notifications';

    protected $description = 'إرسال إشعارات تطبيق المرضى المستحقة (تذكير، اقتراب الدور، النداء، مستند جديد)';

    public function handle(FirebaseMessagingService $messaging, PatientNotificationService $notifications): int
    {
        if (! config('clinic.patient_app.enabled') || ! $messaging->isConfigured()) {
            $this->info('إشعارات تطبيق المرضى غير مفعّلة.');

            return self::SUCCESS;
        }

        $this->info('أُرسل ' . $notifications->dispatchDue() . ' إشعار.');

        return self::SUCCESS;
    }
}
