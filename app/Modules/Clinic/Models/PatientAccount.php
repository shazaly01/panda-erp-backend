<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Models;

use App\Modules\Clinic\Enums\PatientRelationType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class PatientAccount extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected $table = 'clinic_patient_accounts';

    protected $fillable = [
        'full_name',
        'phone',
        'password',
        'phone_verified_at',
        'status',
        'last_login_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'phone_verified_at' => 'datetime',
            'last_login_at'     => 'datetime',
            'password'          => 'hashed',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function patients(): HasMany
    {
        return $this->hasMany(Patient::class, 'patient_account_id');
    }

    public function selfProfile(): HasOne
    {
        return $this->hasOne(Patient::class, 'patient_account_id')
            ->where('relation_type', PatientRelationType::SELF->value);
    }

    public function bookedVisits(): HasMany
    {
        return $this->hasMany(Visit::class, 'booked_by_account_id');
    }

    public function uploadedRecords(): HasMany
    {
        return $this->hasMany(MedicalRecord::class, 'uploaded_by_account_id');
    }
}