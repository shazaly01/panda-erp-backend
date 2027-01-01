<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Models;

use App\Models\User;
use App\Modules\Clinic\Enums\BookingSource;
use App\Modules\Clinic\Enums\MedicalRecordCategory;
use App\Modules\Clinic\Enums\VisitStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Visit extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'clinic_visits';

    protected $fillable = [
        'visit_code',
        'medical_center_id',
        'clinic_shift_id',
        'doctor_id',
        'patient_id',
        'booked_by_account_id',
        'booked_by_user_id',
        'visit_date',
        'booking_source',
        'queue_number',
        'sort_order',
        'status',
        'is_confirmed_by_patient',
        'confirmed_at',
        'check_in_at',
        'entered_at',
        'exited_at',
        'chief_complaint',
        'diagnosis',
        'doctor_notes',
        'follow_up_date',
        'cancelled_reason',
    ];

    protected function casts(): array
    {
        return [
            'medical_center_id'       => 'integer',
            'clinic_shift_id'         => 'integer',
            'doctor_id'               => 'integer',
            'patient_id'              => 'integer',
            'booked_by_account_id'    => 'integer',
            'booked_by_user_id'       => 'integer',
            'visit_date'              => 'date',
            'booking_source'          => BookingSource::class,
            'sort_order'              => 'decimal:4',
            'status'                  => VisitStatus::class,
            'is_confirmed_by_patient' => 'boolean',
            'confirmed_at'            => 'datetime',
            'check_in_at'             => 'datetime',
            'entered_at'              => 'datetime',
            'exited_at'               => 'datetime',
            'follow_up_date'          => 'date',
        ];
    }

    public function scopeOrderedQueue(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    public function scopeActiveQueue(Builder $query): Builder
    {
        return $query->whereIn('status', [
            VisitStatus::WAITING->value,
            VisitStatus::IN_CONSULTATION->value,
            VisitStatus::PENDING_LAB->value,
            VisitStatus::READY_FOR_REVIEW->value,
        ]);
    }

    /** زيارات انتهت دون صورة كرت. ما كتب الطبيب تشخيصه في النظام لا يحتاج إلى كرت. */
    public function scopeMissingCard(Builder $query): Builder
    {
        return $query->where('status', VisitStatus::COMPLETED->value)
            ->where(fn (Builder $q) => $q->whereNull('diagnosis')->orWhere('diagnosis', ''))
            ->whereDoesntHave('medicalRecords', fn (Builder $q) => $q->where('category', MedicalRecordCategory::VISIT_CARD->value));
    }

    /** يضيف has_pending_link: هل ينتظر هذا المريض قرار الاستقبال في ربط ملف قديم؟ */
    public function scopeWithPendingLink(Builder $query): Builder
    {
        return $query->addSelect(['has_pending_link' => PatientLinkRequest::query()
            ->selectRaw('1')
            ->join('clinic_patients as visit_patient', 'visit_patient.id', '=', 'clinic_visits.patient_id')
            ->where('clinic_patient_link_requests.status', PatientLinkRequest::PENDING)
            ->whereHas('patient')
            ->where(fn (Builder $q) => $q
                ->whereColumn('clinic_patient_link_requests.patient_id', 'visit_patient.id')
                ->orWhereColumn('clinic_patient_link_requests.patient_account_id', 'visit_patient.patient_account_id'))
            ->limit(1)]);
    }

    public function medicalCenter(): BelongsTo
    {
        return $this->belongsTo(MedicalCenter::class, 'medical_center_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(ClinicShift::class, 'clinic_shift_id');
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'patient_id');
    }

    public function bookedByAccount(): BelongsTo
    {
        return $this->belongsTo(PatientAccount::class, 'booked_by_account_id');
    }

    public function bookedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'booked_by_user_id');
    }

    public function medicalRecords(): HasMany
    {
        return $this->hasMany(MedicalRecord::class, 'visit_id');
    }

    /** إجابات كرت التخصص */
    public function answers(): HasMany
    {
        return $this->hasMany(VisitAnswer::class, 'visit_id');
    }
}