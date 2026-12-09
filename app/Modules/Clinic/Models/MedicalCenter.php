<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class MedicalCenter extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'clinic_centers';

    protected $fillable = [
        'code',
        'name',
        'english_name',
        'type',
        'phone',
        'email',
        'city',
        'address',
        'logo_path',
        'latitude',
        'longitude',
        'is_active',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'latitude'   => 'decimal:7',
            'longitude'  => 'decimal:7',
            'is_active'  => 'boolean',
            'created_by' => 'integer',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function doctors(): BelongsToMany
    {
        return $this->belongsToMany(Doctor::class, 'clinic_center_doctor', 'medical_center_id', 'doctor_id')
            ->withPivot(['id', 'room_number', 'consultation_minutes', 'max_daily_bookings', 'is_active'])
            ->wherePivotNull('deleted_at')
            ->withTimestamps();
    }

    public function staffUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'clinic_center_staff', 'medical_center_id', 'user_id')
            ->withPivot(['id', 'staff_role', 'is_active'])
            ->wherePivotNull('deleted_at')
            ->withTimestamps();
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(DoctorSchedule::class, 'medical_center_id');
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(ClinicShift::class, 'medical_center_id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class, 'medical_center_id');
    }

    public function medicalRecords(): HasMany
    {
        return $this->hasMany(MedicalRecord::class, 'medical_center_id');
    }
}