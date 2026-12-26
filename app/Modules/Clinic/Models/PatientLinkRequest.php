<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatientLinkRequest extends Model
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    protected $table = 'clinic_patient_link_requests';

    protected $fillable = [
        'patient_account_id',
        'patient_id',
        'status',
        'reviewed_by_user_id',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'patient_account_id'  => 'integer',
            'patient_id'          => 'integer',
            'reviewed_by_user_id' => 'integer',
            'reviewed_at'         => 'datetime',
        ];
    }

    /** الطلبات التي تخص مريضاً، سواء كان هو الملف القديم أو أحد ملفات الحساب. */
    public function scopeForPatient(Builder $query, int $patientId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('patient_id', $patientId)
            ->orWhereIn('patient_account_id', Patient::whereKey($patientId)->whereNotNull('patient_account_id')->select('patient_account_id')));
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PatientAccount::class, 'patient_account_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'patient_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}
