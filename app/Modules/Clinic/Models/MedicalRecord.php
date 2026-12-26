<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Models;

use App\Models\User;
use App\Modules\Clinic\Enums\MedicalRecordCategory;
use App\Modules\Clinic\Enums\RecordUploaderRole;
use App\Modules\Clinic\Enums\VerificationStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class MedicalRecord extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'clinic_medical_records';

    protected $fillable = [
        'patient_id',
        'visit_id',
        'medical_center_id',
        'doctor_id',
        'category',
        'title',
        'record_date',
        'file_path',
        'disk',
        'mime_type',
        'file_size',
        'uploader_role',
        'uploaded_by_user_id',
        'uploaded_by_account_id',
        'verification_status',
        'verified_by_user_id',
        'verified_at',
        'quick_notes',
    ];

    protected function casts(): array
    {
        return [
            'patient_id'             => 'integer',
            'visit_id'               => 'integer',
            'medical_center_id'      => 'integer',
            'doctor_id'              => 'integer',
            'category'               => MedicalRecordCategory::class,
            'record_date'            => 'date',
            'file_size'              => 'integer',
            'uploader_role'          => RecordUploaderRole::class,
            'uploaded_by_user_id'    => 'integer',
            'uploaded_by_account_id' => 'integer',
            'verification_status'    => VerificationStatus::class,
            'verified_by_user_id'    => 'integer',
            'verified_at'            => 'datetime',
        ];
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('verification_status', VerificationStatus::APPROVED->value);
    }

    public function scopeByCategory(Builder $query, MedicalRecordCategory|string $category): Builder
    {
        $value = $category instanceof MedicalRecordCategory ? $category->value : $category;

        return $query->where('category', $value);
    }

    /** المريض لا يرى صورة كرت الزيارة، والطاقم يرى كل المستندات. */
    public function scopeVisibleTo(Builder $query, User|PatientAccount|null $actor): Builder
    {
        return $actor instanceof PatientAccount
            ? $query->where('category', '!=', MedicalRecordCategory::VISIT_CARD->value)
            : $query;
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'patient_id');
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class, 'visit_id');
    }

    public function medicalCenter(): BelongsTo
    {
        return $this->belongsTo(MedicalCenter::class, 'medical_center_id');
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }

    public function uploadedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    public function uploadedByAccount(): BelongsTo
    {
        return $this->belongsTo(PatientAccount::class, 'uploaded_by_account_id');
    }

    public function verifiedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by_user_id');
    }
}