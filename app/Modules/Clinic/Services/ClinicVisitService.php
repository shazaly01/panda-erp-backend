<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Services;

use App\Models\User;
use App\Modules\Clinic\Enums\BookingSource;
use App\Modules\Clinic\Enums\ShiftStatus;
use App\Modules\Clinic\Enums\VisitStatus;
use App\Modules\Clinic\Models\ClinicShift;
use App\Modules\Clinic\Models\Doctor;
use App\Modules\Clinic\Models\DoctorSchedule;
use App\Modules\Clinic\Models\MedicalCenter;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\Visit;
use App\Modules\Core\Services\SequenceService;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClinicVisitService
{
    public function __construct(
        private readonly SequenceService $sequenceService,
        private readonly VisitAnswerService $answerService,
        private readonly SpecialtyCardService $cardService
    ) {}

    public function bookVisit(array $data, User|PatientAccount $actor): Visit
    {
        return DB::transaction(function () use ($data, $actor): Visit {
            $centerId = (int) $data['medical_center_id'];
            $doctorId = (int) $data['doctor_id'];
            $patientId = (int) $data['patient_id'];
            $visitDate = Carbon::parse($data['visit_date'])->toDateString();

            $centerAssignment = $this->activeAssignment($doctorId, $centerId);
            $patient = Patient::findOrFail($patientId);

            if ($actor instanceof PatientAccount) {
                if ((int) $patient->patient_account_id !== (int) $actor->id) {
                    throw ValidationException::withMessages([
                        'patient_id' => ['ملف المريض المحدد لا يتبع لحسابك.'],
                    ]);
                }
                $bookingSource = BookingSource::APP;
            } else {
                $bookingSource = isset($data['booking_source'])
                    ? BookingSource::from((string) $data['booking_source'])
                    : BookingSource::WALK_IN;

                // مصدر التطبيق للمريض وحده، ومن يُحجز له ليوم قادم لم يحضر بعد مهما كان النوع المرسل
                if ($bookingSource === BookingSource::APP || $visitDate > today()->toDateString()) {
                    $bookingSource = BookingSource::RECEPTION;
                }
            }

            $shift = $this->resolveShiftForBooking(
                $centerId,
                $doctorId,
                $visitDate,
                isset($data['clinic_shift_id']) ? (int) $data['clinic_shift_id'] : null,
                $actor,
                isset($data['schedule_id']) ? (int) $data['schedule_id'] : null
            );

            $this->ensureNotAlreadyBooked($shift, $patient->id);

            if ($bookingSource !== BookingSource::EMERGENCY) {
                $this->ensureShiftHasRoom($shift, $centerAssignment);
            }

            $visitCode = $this->sequenceService->generateNumber('clinic_visit_code');
            $queueNumber = $this->generateQueueNumber($shift->id, $bookingSource);
            $sortOrder = $this->calculateInitialSortOrder($shift->id, $bookingSource);

            $isImmediateArrival = in_array($bookingSource, [BookingSource::WALK_IN, BookingSource::EMERGENCY], true);
            $now = now();

            $visit = Visit::create([
                'visit_code'              => $visitCode,
                'medical_center_id'       => $centerId,
                'clinic_shift_id'         => $shift->id,
                'doctor_id'               => $doctorId,
                'patient_id'              => $patient->id,
                'booked_by_account_id'    => $actor instanceof PatientAccount ? $actor->id : $patient->patient_account_id,
                'booked_by_user_id'       => $actor instanceof User ? $actor->id : null,
                'visit_date'              => $visitDate,
                'booking_source'          => $bookingSource,
                'queue_number'            => $queueNumber,
                'sort_order'              => $sortOrder,
                'status'                  => $isImmediateArrival ? VisitStatus::WAITING : VisitStatus::BOOKED,
                'is_confirmed_by_patient' => $isImmediateArrival,
                'confirmed_at'            => $isImmediateArrival ? $now : null,
                'check_in_at'             => $isImmediateArrival ? $now : null,
                'chief_complaint'         => $data['chief_complaint'] ?? null,
            ]);

            if ($actor instanceof User) {
                $this->answerService->save($visit, $data['answers'] ?? [], $actor);
                $visit->load('answers.field');
            }

            return $visit->load(['medicalCenter', 'shift', 'doctor.user', 'doctor.specialty', 'patient']);
        });
    }

    /** يحفظ ما أُرسل فقط، فلا يمسح من يعمل على حقل ما كتبه غيره في حقل آخر. */
    public function updateDetails(Visit $visit, array $data, User $actor): Visit
    {
        return DB::transaction(function () use ($visit, $data, $actor): Visit {
            $locked = Visit::whereKey($visit->id)->lockForUpdate()->firstOrFail();
            $locked->update(Arr::except($data, 'answers'));
            $this->answerService->save($locked, $data['answers'] ?? [], $actor);

            return $locked->fresh(['medicalCenter', 'shift', 'doctor.user', 'patient', 'answers.field']);
        });
    }

    /**
     * ينقل موعداً لم يحضر صاحبه بعد إلى فترة أخرى. الزيارة نفسها تنتقل، فلا يضيع الموعد القديم إذا تعذر الجديد.
     */
    public function moveVisit(Visit $visit, int $doctorId, string $visitDate, int $scheduleId, User $actor): Visit
    {
        return DB::transaction(function () use ($visit, $doctorId, $visitDate, $scheduleId, $actor): Visit {
            $locked = Visit::whereKey($visit->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [VisitStatus::BOOKED, VisitStatus::CONFIRMED], true)) {
                throw ValidationException::withMessages([
                    'status' => ['لا يمكن تغيير موعد حضر صاحبه أو انتهى.'],
                ]);
            }

            $centerId = (int) $locked->medical_center_id;
            $date = Carbon::parse($visitDate)->toDateString();
            $centerAssignment = $this->activeAssignment($doctorId, $centerId);
            $shift = $this->resolveShiftForBooking($centerId, $doctorId, $date, null, $actor, $scheduleId);

            // ضغطة مكررة على الموعد نفسه: لا نغيّر رقم الدور
            if ($shift->id !== (int) $locked->clinic_shift_id) {
                $this->ensureNotAlreadyBooked($shift, (int) $locked->patient_id);
                $this->ensureShiftHasRoom($shift, $centerAssignment);

                $locked->update([
                    'clinic_shift_id'         => $shift->id,
                    'doctor_id'               => $doctorId,
                    'visit_date'              => $date,
                    'queue_number'            => $this->generateQueueNumber($shift->id, $locked->booking_source),
                    'sort_order'              => $this->calculateInitialSortOrder($shift->id, $locked->booking_source),
                    'status'                  => VisitStatus::BOOKED,
                    'is_confirmed_by_patient' => false,
                    'confirmed_at'            => null,
                ]);
            }

            return $locked->fresh(['medicalCenter', 'shift', 'doctor.user', 'doctor.specialty', 'patient']);
        }, 3);
    }

    public function confirmByPatient(Visit $visit): Visit
    {
        return DB::transaction(function () use ($visit): Visit {
            $locked = Visit::whereKey($visit->id)->lockForUpdate()->firstOrFail();

            if ($locked->status->isTerminal()) {
                throw ValidationException::withMessages([
                    'status' => ['لا يمكن تأكيد زيارة منتهية أو ملغاة.'],
                ]);
            }

            $updates = [
                'is_confirmed_by_patient' => true,
                'confirmed_at'            => $locked->confirmed_at ?? now(),
            ];

            if ($locked->status === VisitStatus::BOOKED) {
                $updates['status'] = VisitStatus::CONFIRMED;
            }

            $locked->update($updates);

            return $locked->fresh(['medicalCenter', 'shift', 'doctor.user', 'patient']);
        });
    }

    public function checkIn(Visit $visit): Visit
    {
        return DB::transaction(function () use ($visit): Visit {
            $locked = Visit::whereKey($visit->id)->lockForUpdate()->firstOrFail();

            $allowed = [
                VisitStatus::BOOKED,
                VisitStatus::CONFIRMED,
                VisitStatus::SKIPPED_LATE,
            ];

            if (! in_array($locked->status, $allowed, true)) {
                throw ValidationException::withMessages([
                    'status' => ['لا يمكن تسجيل حضور هذه الزيارة في حالتها الحالية.'],
                ]);
            }

            $updates = [
                'status'                  => VisitStatus::WAITING,
                'check_in_at'             => now(),
                'is_confirmed_by_patient' => true,
                'confirmed_at'            => $locked->confirmed_at ?? now(),
            ];

            if ($locked->status === VisitStatus::SKIPPED_LATE) {
                $maxSort = Visit::where('clinic_shift_id', $locked->clinic_shift_id)
                    ->lockForUpdate()
                    ->max('sort_order');
                $updates['sort_order'] = ((float) ($maxSort ?? 0)) + 100.0;
            }

            $locked->update($updates);

            return $locked->fresh(['medicalCenter', 'shift', 'doctor.user', 'patient']);
        });
    }

    public function callNext(Visit $visit): Visit
    {
        return DB::transaction(function () use ($visit): Visit {
            $locked = Visit::whereKey($visit->id)->lockForUpdate()->firstOrFail();

            $allowed = [
                VisitStatus::WAITING,
                VisitStatus::READY_FOR_REVIEW,
            ];

            if (! in_array($locked->status, $allowed, true)) {
                throw ValidationException::withMessages([
                    'status' => ['المريض ليس في قائمة الانتظار الجاهزة للدخول.'],
                ]);
            }

            $shift = ClinicShift::whereKey($locked->clinic_shift_id)->lockForUpdate()->firstOrFail();

            if ($shift->status === ShiftStatus::CLOSED) {
                throw ValidationException::withMessages([
                    'clinic_shift_id' => ['الوردية مغلقة ولا يمكن استدعاء مرضى جدد.'],
                ]);
            }

            if ($shift->status === ShiftStatus::PAUSED) {
                throw ValidationException::withMessages([
                    'clinic_shift_id' => ['الوردية متوقفة مؤقتاً حالياً، يرجى استئنافها أولاً قبل استدعاء المرضى.'],
                ]);
            }

            $hasActiveConsultation = Visit::where('clinic_shift_id', $shift->id)
                ->where('id', '!=', $locked->id)
                ->where('status', VisitStatus::IN_CONSULTATION->value)
                ->lockForUpdate()
                ->exists();

            if ($hasActiveConsultation) {
                throw ValidationException::withMessages([
                    'status' => ['يوجد مريض آخر داخل غرفة الطبيب حالياً، يرجى إنهاء زيارته أو تحويله للمعمل أولاً.'],
                ]);
            }

            if ($shift->status === ShiftStatus::SCHEDULED) {
                $shift->update([
                    'status'            => ShiftStatus::ACTIVE,
                    'actual_start_time' => $shift->actual_start_time ?? now(),
                ]);
            }

            $locked->update([
                'status'     => VisitStatus::IN_CONSULTATION,
                'entered_at' => $locked->entered_at ?? now(),
            ]);

            return $locked->fresh(['medicalCenter', 'shift', 'doctor.user', 'patient']);
        });
    }

    /**
     * «التالي»: ينهي زيارة من في الغرفة ويستدعي أول المنتظرين في خطوة واحدة.
     * الوردية المتوقفة أو الدور الفارغ: تنتهي الزيارة الحالية فقط.
     *
     * @param int|null $expectedCurrentId المريض الذي يراه الموظف في الغرفة؛ اختلافه يعني ضغطة مكررة أو شاشة قديمة
     * @return array{finished: ?Visit, called: ?Visit}
     */
    public function advanceQueue(ClinicShift $shift, ?int $expectedCurrentId): array
    {
        return DB::transaction(function () use ($shift, $expectedCurrentId): array {
            $lockedShift = ClinicShift::whereKey($shift->id)->lockForUpdate()->firstOrFail();

            if ($lockedShift->status === ShiftStatus::CLOSED) {
                throw ValidationException::withMessages([
                    'clinic_shift_id' => ['الوردية مغلقة ولا يمكن استدعاء مرضى جدد.'],
                ]);
            }

            $current = Visit::where('clinic_shift_id', $lockedShift->id)
                ->where('status', VisitStatus::IN_CONSULTATION->value)
                ->lockForUpdate()
                ->first();

            if ($current?->id !== $expectedCurrentId) {
                throw ValidationException::withMessages([
                    'current_visit_id' => ['تغيّر الدور قبل قليل، راجع اسم المريض الموجود في الغرفة ثم أعد المحاولة.'],
                ]);
            }

            $isPaused = $lockedShift->status === ShiftStatus::PAUSED;
            $next = $isPaused ? null : Visit::where('clinic_shift_id', $lockedShift->id)
                ->whereIn('status', [VisitStatus::WAITING->value, VisitStatus::READY_FOR_REVIEW->value])
                ->orderedQueue()
                ->lockForUpdate()
                ->first();

            if ($current === null && $next === null) {
                throw ValidationException::withMessages([
                    'clinic_shift_id' => [$isPaused
                        ? 'الوردية متوقفة مؤقتاً حالياً، يرجى استئنافها أولاً قبل استدعاء المرضى.'
                        : 'لا يوجد مرضى في الانتظار.'],
                ]);
            }

            return [
                'finished' => $current ? $this->complete($current) : null,
                'called'   => $next ? $this->callNext($next) : null,
            ];
        }, 3);
    }

    public function sendToLab(Visit $visit, ?string $doctorNotes = null): Visit
    {
        return DB::transaction(function () use ($visit, $doctorNotes): Visit {
            $locked = Visit::whereKey($visit->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== VisitStatus::IN_CONSULTATION) {
                throw ValidationException::withMessages([
                    'status' => ['يمكن تحويل المريض للمعمل فقط أثناء وجوده داخل غرفة الكشف.'],
                ]);
            }

            $updates = [
                'status' => VisitStatus::PENDING_LAB,
            ];

            if ($doctorNotes !== null) {
                $updates['doctor_notes'] = $doctorNotes;
            }

            $locked->update($updates);

            return $locked->fresh(['medicalCenter', 'shift', 'doctor.user', 'patient']);
        });
    }

    public function markReadyForReview(Visit $visit): Visit
    {
        return DB::transaction(function () use ($visit): Visit {
            $locked = Visit::whereKey($visit->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== VisitStatus::PENDING_LAB) {
                throw ValidationException::withMessages([
                    'status' => ['الزيارة ليست في حالة انتظار نتائج المعمل أو الأشعة.'],
                ]);
            }

            $prioritySortOrder = $this->calculatePriorityReturnSortOrder($locked->clinic_shift_id, $locked->id);

            $locked->update([
                'status'     => VisitStatus::READY_FOR_REVIEW,
                'sort_order' => $prioritySortOrder,
            ]);

            return $locked->fresh(['medicalCenter', 'shift', 'doctor.user', 'patient']);
        });
    }

    public function skipLate(Visit $visit): Visit
    {
        return DB::transaction(function () use ($visit): Visit {
            $locked = Visit::whereKey($visit->id)->lockForUpdate()->firstOrFail();

            $allowed = [
                VisitStatus::WAITING,
                VisitStatus::READY_FOR_REVIEW,
                VisitStatus::IN_CONSULTATION,
            ];

            if (! in_array($locked->status, $allowed, true)) {
                throw ValidationException::withMessages([
                    'status' => ['لا يمكن تأجيل هذه الزيارة كمتأخر في حالتها الحالية.'],
                ]);
            }

            $updates = [
                'status' => VisitStatus::SKIPPED_LATE,
            ];

            // نودي عليه ولم يدخل: وقت الدخول لم يحدث، وبقاؤه يفسد تقدير الانتظار لمن بعده
            if ($locked->status === VisitStatus::IN_CONSULTATION) {
                $updates['entered_at'] = null;
            }

            $locked->update($updates);

            return $locked->fresh(['medicalCenter', 'shift', 'doctor.user', 'patient']);
        });
    }

    public function complete(Visit $visit, array $clinicalData = [], ?User $actor = null): Visit
    {
        return DB::transaction(function () use ($visit, $clinicalData, $actor): Visit {
            $locked = Visit::whereKey($visit->id)->lockForUpdate()->firstOrFail();

            $completableStatuses = [
                VisitStatus::IN_CONSULTATION,
                VisitStatus::WAITING,
                VisitStatus::READY_FOR_REVIEW,
                VisitStatus::PENDING_LAB,
            ];

            if (! in_array($locked->status, $completableStatuses, true)) {
                throw ValidationException::withMessages([
                    'status' => ['لا يمكن إنهاء زيارة لم يتم تسجيل حضورها الفعلي أو هي منتهية مسبقاً.'],
                ]);
            }

            $now = now();

            $updates = [
                'status'     => VisitStatus::COMPLETED,
                'entered_at' => $locked->entered_at ?? $now,
                'exited_at'  => $now,
            ];

            foreach (['chief_complaint', 'diagnosis', 'doctor_notes', 'follow_up_date'] as $field) {
                if (array_key_exists($field, $clinicalData)) {
                    $updates[$field] = $clinicalData[$field];
                }
            }

            $locked->update($updates);
            $this->answerService->save($locked, $clinicalData['answers'] ?? [], $actor);
            $this->cardService->countUsage($locked);

            return $locked->fresh(['medicalCenter', 'shift', 'doctor.user', 'patient', 'medicalRecords', 'answers.field']);
        });
    }

    public function cancel(Visit $visit, ?string $reason = null): Visit
    {
        return DB::transaction(function () use ($visit, $reason): Visit {
            $locked = Visit::whereKey($visit->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === VisitStatus::COMPLETED) {
                throw ValidationException::withMessages([
                    'status' => ['لا يمكن إلغاء زيارة مكتملة.'],
                ]);
            }

            if ($locked->status === VisitStatus::CANCELLED) {
                return $locked;
            }

            $locked->update([
                'status'           => VisitStatus::CANCELLED,
                'cancelled_reason' => $reason,
            ]);

            return $locked->fresh(['medicalCenter', 'shift', 'doctor.user', 'patient']);
        });
    }

    /** المريض يلغي قبل تسجيل حضوره فقط؛ بعده يصبح القرار للاستقبال. */
    public function cancelByPatient(Visit $visit, ?string $reason = null): Visit
    {
        return DB::transaction(function () use ($visit, $reason): Visit {
            $locked = Visit::whereKey($visit->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [VisitStatus::BOOKED, VisitStatus::CONFIRMED], true)) {
                throw ValidationException::withMessages([
                    'status' => ['لا يمكن إلغاء الموعد بعد تسجيل الحضور، يرجى مراجعة الاستقبال.'],
                ]);
            }

            return $this->cancel($locked, $reason);
        });
    }

    public function reorder(Visit $visit, float $newSortOrder): Visit
    {
        return DB::transaction(function () use ($visit, $newSortOrder): Visit {
            $locked = Visit::whereKey($visit->id)->lockForUpdate()->firstOrFail();
            $locked->update(['sort_order' => $newSortOrder]);

            return $locked->fresh(['medicalCenter', 'shift', 'doctor.user', 'patient']);
        });
    }

    protected function activeAssignment(int $doctorId, int $centerId): MedicalCenter
    {
        $assignment = Doctor::active()->findOrFail($doctorId)->medicalCenters()
            ->where('clinic_centers.id', $centerId)
            ->where('clinic_centers.is_active', true)
            ->wherePivot('is_active', true)
            ->first();

        if (! $assignment) {
            throw ValidationException::withMessages([
                'doctor_id' => ['الطبيب غير متاح أو غير مرتبط بهذا المركز الصحي.'],
            ]);
        }

        return $assignment;
    }

    protected function ensureNotAlreadyBooked(ClinicShift $shift, int $patientId): void
    {
        $duplicateExists = Visit::where('clinic_shift_id', $shift->id)
            ->where('patient_id', $patientId)
            ->whereNotIn('status', [
                VisitStatus::COMPLETED->value,
                VisitStatus::CANCELLED->value,
                VisitStatus::NO_SHOW->value,
            ])
            ->lockForUpdate()
            ->exists();

        if ($duplicateExists) {
            throw ValidationException::withMessages([
                'patient_id' => ['يوجد حجز نشط مسبق لهذا المريض في نفس الفترة.'],
            ]);
        }
    }

    protected function ensureShiftHasRoom(ClinicShift $shift, MedicalCenter $assignment): void
    {
        $maxBookings = $shift->schedule?->max_bookings
            ?? ($assignment->pivot->max_daily_bookings !== null ? (int) $assignment->pivot->max_daily_bookings : null);

        if ($maxBookings === null) {
            return;
        }

        $activeBookingsCount = Visit::where('clinic_shift_id', $shift->id)
            ->whereNotIn('status', [
                VisitStatus::CANCELLED->value,
                VisitStatus::NO_SHOW->value,
            ])
            ->lockForUpdate()
            ->count();

        if ($activeBookingsCount >= $maxBookings) {
            throw ValidationException::withMessages([
                'clinic_shift_id' => ['اكتمل الحد الأقصى للحجوزات في هذه الفترة.'],
            ]);
        }
    }

    protected function resolveShiftForBooking(
        int $centerId,
        int $doctorId,
        string $visitDate,
        ?int $requestedShiftId,
        User|PatientAccount $actor,
        ?int $requestedScheduleId = null
    ): ClinicShift {
        if ($requestedShiftId !== null) {
            $shift = ClinicShift::whereKey($requestedShiftId)->lockForUpdate()->firstOrFail();

            if (
                (int) $shift->medical_center_id !== $centerId ||
                (int) $shift->doctor_id !== $doctorId ||
                $shift->shift_date->toDateString() !== $visitDate
            ) {
                throw ValidationException::withMessages([
                    'clinic_shift_id' => ['الوردية المحددة لا تطابق المركز أو الطبيب أو تاريخ الزيارة.'],
                ]);
            }

            if (! $shift->status->isAcceptingQueue()) {
                throw ValidationException::withMessages([
                    'clinic_shift_id' => ['الوردية المحددة مغلقة ولا تقبل حجوزات جديدة.'],
                ]);
            }

            return $shift;
        }

        // قفل الطبيب يمنع حجزين متزامنين من إنشاء ورديتين لنفس الفترة
        Doctor::whereKey($doctorId)->lockForUpdate()->first();

        if ($requestedScheduleId !== null) {
            return $this->resolveShiftForSchedule($centerId, $doctorId, $visitDate, $requestedScheduleId, $actor);
        }

        $existingShift = ClinicShift::where('medical_center_id', $centerId)
            ->where('doctor_id', $doctorId)
            ->whereDate('shift_date', $visitDate)
            ->open()
            ->orderBy('id')
            ->lockForUpdate()
            ->first();

        if ($existingShift) {
            return $existingShift;
        }

        $dayOfWeek = Carbon::parse($visitDate)->dayOfWeek;
        $schedule = DoctorSchedule::active()
            ->where('medical_center_id', $centerId)
            ->where('doctor_id', $doctorId)
            ->forDay($dayOfWeek)
            ->orderBy('start_time')
            ->get()
            // نتجاوز الفترة التي انتهى وقتها أو أُغلقت ورديتها حتى لا تُنشأ لها وردية ثانية
            ->first(fn (DoctorSchedule $candidate): bool => ! $candidate->hasEndedOn($visitDate)
                && ! ClinicShift::forSchedule($candidate)->forDate($visitDate)->lockForUpdate()->exists());

        if ($schedule) {
            return $this->createShiftFromSchedule($schedule, $visitDate, $actor);
        }

        // دون جدول دوام تُفتح وردية لليوم فقط، لأنها تبدأ الآن
        if ($actor instanceof User && $visitDate === today()->toDateString()) {
            return ClinicShift::create([
                'medical_center_id' => $centerId,
                'doctor_id'         => $doctorId,
                'shift_date'        => $visitDate,
                'shift_label'       => 'وردية مفتوحة',
                'status'            => ShiftStatus::ACTIVE,
                'actual_start_time' => now(),
                'opened_by_user_id' => $actor->id,
            ]);
        }

        throw ValidationException::withMessages([
            'visit_date' => ['لا يوجد جدول دوام متاح للطبيب في هذا المركز بالتاريخ المختار.'],
        ]);
    }

    /** وردية الفترة التي اختارها المريض أو الموظف: القائمة إن وُجدت، وإلا تُنشأ من جدول الدوام. */
    protected function resolveShiftForSchedule(
        int $centerId,
        int $doctorId,
        string $visitDate,
        int $scheduleId,
        User|PatientAccount $actor
    ): ClinicShift {
        $schedule = DoctorSchedule::active()
            ->whereKey($scheduleId)
            ->where('medical_center_id', $centerId)
            ->where('doctor_id', $doctorId)
            ->forDay(Carbon::parse($visitDate)->dayOfWeek)
            ->first();

        if (! $schedule) {
            throw ValidationException::withMessages([
                'schedule_id' => ['الفترة المختارة غير متاحة لهذا الطبيب في التاريخ المحدد.'],
            ]);
        }

        if ($actor instanceof PatientAccount && $schedule->hasEndedOn($visitDate)) {
            throw ValidationException::withMessages([
                'schedule_id' => ['انتهت هذه الفترة، يرجى اختيار فترة أخرى.'],
            ]);
        }

        $shifts = ClinicShift::forSchedule($schedule)->forDate($visitDate)->orderBy('id')->lockForUpdate()->get();
        $openShift = $shifts->first(fn (ClinicShift $shift): bool => $shift->status->isAcceptingQueue());

        if ($openShift) {
            return $openShift;
        }

        if ($shifts->isNotEmpty()) {
            throw ValidationException::withMessages([
                'schedule_id' => ['أُغلقت هذه الفترة ولا تقبل حجوزات جديدة.'],
            ]);
        }

        return $this->createShiftFromSchedule($schedule, $visitDate, $actor);
    }

    protected function createShiftFromSchedule(DoctorSchedule $schedule, string $visitDate, User|PatientAccount $actor): ClinicShift
    {
        return ClinicShift::create([
            'medical_center_id'    => $schedule->medical_center_id,
            'doctor_id'            => $schedule->doctor_id,
            'schedule_id'          => $schedule->id,
            'shift_date'           => $visitDate,
            'shift_label'          => $schedule->shift_label,
            'scheduled_start_time' => $schedule->start_time,
            'scheduled_end_time'   => $schedule->end_time,
            'status'               => ShiftStatus::SCHEDULED,
            'opened_by_user_id'    => $actor instanceof User ? $actor->id : null,
        ]);
    }

    protected function generateQueueNumber(int $shiftId, BookingSource $source): string
    {
        $prefix = $source->queuePrefix() . '-';

        // آخر رقم لا عدد الحجوزات: الموعد المنقول يترك مكانه فارغاً، والعدّ يكرر رقم غيره
        $lastNumber = Visit::withTrashed()
            ->where('clinic_shift_id', $shiftId)
            ->where('queue_number', 'like', $prefix . '%')
            ->lockForUpdate()
            ->pluck('queue_number')
            ->max(fn (string $number): int => (int) substr($number, strlen($prefix)));

        return sprintf('%s%03d', $prefix, (int) $lastNumber + 1);
    }

    protected function calculateInitialSortOrder(int $shiftId, BookingSource $source): float
    {
        if ($source === BookingSource::EMERGENCY) {
            $firstWaiting = Visit::where('clinic_shift_id', $shiftId)
                ->whereIn('status', [
                    VisitStatus::WAITING->value,
                    VisitStatus::READY_FOR_REVIEW->value,
                ])
                ->orderBy('sort_order')
                ->lockForUpdate()
                ->first();

            if ($firstWaiting) {
                $previousBeforeWaiting = Visit::where('clinic_shift_id', $shiftId)
                    ->where('sort_order', '<', $firstWaiting->sort_order)
                    ->orderByDesc('sort_order')
                    ->lockForUpdate()
                    ->first();

                if ($previousBeforeWaiting) {
                    return round(((float) $previousBeforeWaiting->sort_order + (float) $firstWaiting->sort_order) / 2, 4);
                }

                return round(((float) $firstWaiting->sort_order) - 10.0, 4);
            }
        }

        $maxSort = Visit::where('clinic_shift_id', $shiftId)
            ->lockForUpdate()
            ->max('sort_order');

        return round(((float) ($maxSort ?? 0)) + 100.0, 4);
    }

    protected function calculatePriorityReturnSortOrder(int $shiftId, int $excludeVisitId): float
    {
        $firstRegularWaiting = Visit::where('clinic_shift_id', $shiftId)
            ->where('id', '!=', $excludeVisitId)
            ->where('status', VisitStatus::WAITING->value)
            ->orderBy('sort_order')
            ->lockForUpdate()
            ->first();

        if (! $firstRegularWaiting) {
            $maxSort = Visit::where('clinic_shift_id', $shiftId)
                ->where('id', '!=', $excludeVisitId)
                ->lockForUpdate()
                ->max('sort_order');

            return round(((float) ($maxSort ?? 0)) + 100.0, 4);
        }

        $previousVisit = Visit::where('clinic_shift_id', $shiftId)
            ->where('id', '!=', $excludeVisitId)
            ->where('sort_order', '<', $firstRegularWaiting->sort_order)
            ->orderByDesc('sort_order')
            ->lockForUpdate()
            ->first();

        if ($previousVisit) {
            return round(((float) $previousVisit->sort_order + (float) $firstRegularWaiting->sort_order) / 2, 4);
        }

        return round(((float) $firstRegularWaiting->sort_order) - 10.0, 4);
    }
}