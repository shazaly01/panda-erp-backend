<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Services;

use App\Modules\Clinic\Enums\MedicalRecordCategory;
use App\Modules\Clinic\Enums\RecordUploaderRole;
use App\Modules\Clinic\Enums\ShiftStatus;
use App\Modules\Clinic\Enums\VerificationStatus;
use App\Modules\Clinic\Enums\VisitStatus;
use App\Modules\Clinic\Models\MedicalRecord;
use App\Modules\Clinic\Models\PatientDevice;
use App\Modules\Clinic\Models\PatientNotification;
use App\Modules\Clinic\Models\Visit;
use Illuminate\Database\Eloquent\Builder;

/**
 * يقرأ حالة الطابور دورياً ويرسل الإشعارات المستحقة، دون أي ارتباط بعمليات الاستقبال والطبيب.
 * النصوص عامة عمداً: لا تذكر اسماً أو تخصصاً أو نتيجة لأنها تظهر على شاشة القفل.
 */
class PatientNotificationService
{
    private const MAX_ATTEMPTS = 3;
    private const FRESH_MINUTES = 10;
    private const REMINDER_WINDOW_HOURS = 3;
    private const RUN_SECONDS = 45;

    private const MESSAGES = [
        'reminder'     => ['موعدك غداً', 'هل ستحضر؟ أكّد موعدك أو ألغِه من التطبيق.', 43200],
        'near_turn'    => ['اقترب دورك', 'يرجى التواجد قرب غرفة الكشف.', 900],
        'called'       => ['حان دورك', 'تفضل بالدخول إلى غرفة الكشف.', 600],
        'review_ready' => ['دورك بأولوية', 'تم استلام المطلوب، يرجى البقاء قرب غرفة الكشف.', 900],
        'late'         => ['تم النداء عليك', 'راجع الاستقبال لاستعادة دورك.', 1800],
        'new_document' => ['أُضيف مستند جديد', 'افتح التطبيق للاطلاع عليه.', 86400],
    ];

    private float $deadline = 0;

    public function __construct(
        private readonly FirebaseMessagingService $messaging,
        private readonly PatientQueueService $queueService
    ) {}

    public function dispatchDue(): int
    {
        // إذا تعطل Firebase يتوقف التشغيل الحالي قبل موعد التشغيل التالي، ويُستكمل الباقي في الدقيقة التالية
        $this->deadline = microtime(true) + self::RUN_SECONDS;

        return $this->notifyQueue()
            + $this->remindTomorrowVisits()
            + $this->notifyNewDocuments();
    }

    private function remindTomorrowVisits(): int
    {
        $hour = (int) config('clinic.patient_app.notifications.reminder_hour');

        if (now()->hour < $hour || now()->hour >= $hour + self::REMINDER_WINDOW_HOURS) {
            return 0;
        }

        return $this->visits()
            ->whereDate('visit_date', today()->addDay()->toDateString())
            ->whereIn('status', [VisitStatus::BOOKED->value, VisitStatus::CONFIRMED->value])
            ->get()
            ->sum(fn (Visit $visit): int => $this->notifyVisit($visit, 'reminder', "reminder:{$visit->id}:{$visit->visit_date->toDateString()}"));
    }

    private function notifyQueue(): int
    {
        $visits = $this->visits()
            ->whereDate('visit_date', today()->toDateString())
            ->whereIn('status', [
                VisitStatus::BOOKED->value,
                VisitStatus::CONFIRMED->value,
                VisitStatus::WAITING->value,
                VisitStatus::IN_CONSULTATION->value,
                VisitStatus::READY_FOR_REVIEW->value,
                VisitStatus::SKIPPED_LATE->value,
            ])
            ->whereHas('shift', fn (Builder $query) => $query->where('status', ShiftStatus::ACTIVE->value))
            ->orderBy('id')
            ->get();

        return $visits->sum(function (Visit $visit): int {
            $isFresh = $visit->updated_at->greaterThanOrEqualTo(now()->subMinutes(self::FRESH_MINUTES));

            return match ($visit->status) {
                VisitStatus::IN_CONSULTATION  => $isFresh ? $this->notifyCalled($visit) : 0,
                VisitStatus::READY_FOR_REVIEW => $isFresh ? $this->notifyVisit($visit, 'review_ready', "review_ready:{$visit->id}") : 0,
                VisitStatus::SKIPPED_LATE     => $isFresh ? $this->notifyVisit($visit, 'late', "late:{$visit->id}") : 0,
                default                       => $this->notifyNearTurn($visit),
            };
        });
    }

    private function notifyNearTurn(Visit $visit): int
    {
        $threshold = (int) config('clinic.patient_app.notifications.near_turn_threshold');

        return $this->queueService->expectedAheadOf($visit) <= $threshold
            ? $this->notifyVisit($visit, 'near_turn', "near_turn:{$visit->id}")
            : 0;
    }

    /** يُنادى المريض مرة عند أول دخول، ومرة أخرى إن عاد من المعمل. */
    private function notifyCalled(Visit $visit): int
    {
        $returnedFromLab = PatientNotification::where('dedupe_key', "review_ready:{$visit->id}")->exists();

        if (! $returnedFromLab && $visit->entered_at?->lessThan(now()->subMinutes(self::FRESH_MINUTES))) {
            return 0;
        }

        return $this->notifyVisit($visit, 'called', "called:{$visit->id}:" . ($returnedFromLab ? 'review' : 'first'));
    }

    private function notifyNewDocuments(): int
    {
        return MedicalRecord::query()
            ->with('patient:id,patient_account_id')
            ->where('created_at', '>=', now()->subHour())
            ->where('uploader_role', '!=', RecordUploaderRole::PATIENT->value)
            ->where('verification_status', VerificationStatus::APPROVED->value)
            ->where('category', '!=', MedicalRecordCategory::VISIT_CARD->value)
            ->whereHas('patient.account', fn (Builder $query) => $query->where('status', 'active'))
            ->get()
            ->sum(fn (MedicalRecord $record): int => $this->notify(
                (int) $record->patient->patient_account_id,
                null,
                'new_document',
                "new_document:{$record->id}",
                ['medical_record_id' => $record->id]
            ));
    }

    /** @return Builder<Visit> زيارات لها حساب تطبيق نشط */
    private function visits(): Builder
    {
        return Visit::query()
            ->with(['patient:id,patient_account_id'])
            ->whereHas('patient.account', fn (Builder $query) => $query->where('status', 'active'));
    }

    private function notifyVisit(Visit $visit, string $type, string $dedupeKey): int
    {
        return $this->notify((int) $visit->patient->patient_account_id, $visit->id, $type, $dedupeKey, ['visit_id' => $visit->id]);
    }

    private function notify(int $accountId, ?int $visitId, string $type, string $dedupeKey, array $data): int
    {
        if (microtime(true) >= $this->deadline) {
            return 0;
        }

        $notification = PatientNotification::firstOrCreate(
            ['dedupe_key' => $dedupeKey],
            ['patient_account_id' => $accountId, 'visit_id' => $visitId, 'type' => $type, 'status' => PatientNotification::PENDING, 'attempts' => 0]
        );

        if ($notification->status !== PatientNotification::PENDING || $notification->attempts >= self::MAX_ATTEMPTS) {
            return 0;
        }

        $devices = PatientDevice::where('patient_account_id', $accountId)->get();

        if ($devices->isEmpty()) {
            $notification->update(['status' => PatientNotification::SKIPPED]);

            return 0;
        }

        [$title, $body, $ttl] = self::MESSAGES[$type];
        $data = ['type' => $type] + $data + array_filter(['clinic_code' => config('clinic.patient_app.notifications.clinic_code')]);
        $delivered = $devices->filter(fn (PatientDevice $device): bool => $this->messaging->send($device, $title, $body, $data, $ttl));

        $notification->update([
            'attempts' => $notification->attempts + 1,
            'status'   => $delivered->isNotEmpty() ? PatientNotification::SENT : PatientNotification::PENDING,
            'sent_at'  => $delivered->isNotEmpty() ? now() : null,
        ]);

        return $delivered->isNotEmpty() ? 1 : 0;
    }
}
