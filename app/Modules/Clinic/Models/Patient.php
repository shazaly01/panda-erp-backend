<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Models;

use App\Models\User;
use App\Modules\Clinic\Enums\Gender;
use App\Modules\Clinic\Enums\PatientRelationType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Patient extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'clinic_patients';

    protected $fillable = [
        'patient_account_id',
        'file_number',
        'full_name',
        'phone',
        'gender',
        'birth_date',
        'birth_date_is_approximate',
        'blood_type',
        'relation_type',
        'medical_alerts',
        'chronic_diseases',
        'notes',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'patient_account_id' => 'integer',
            'gender'             => Gender::class,
            'birth_date'         => 'date',
            'birth_date_is_approximate' => 'boolean',
            'relation_type'      => PatientRelationType::class,
            'created_by_user_id' => 'integer',
        ];
    }

    public function scopeSearch(Builder $query, string $term): Builder
    {
        $term = trim($term);

        return $query->where(function (Builder $q) use ($term): void {
            $q->where('full_name', 'like', "%{$term}%")
                ->orWhere('file_number', 'like', "%{$term}%")
                ->orWhere('phone', 'like', "%{$term}%");
        });
    }

    public function age(): ?int
    {
        return $this->birth_date?->age;
    }

    /** لمن هم دون السنتين: «0 سنة» لا تفيد الطبيب. */
    public function ageInMonths(): ?int
    {
        return $this->birth_date ? (int) $this->birth_date->diffInMonths(now()) : null;
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PatientAccount::class, 'patient_account_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class, 'patient_id');
    }

    public function medicalRecords(): HasMany
    {
        return $this->hasMany(MedicalRecord::class, 'patient_id');
    }
}