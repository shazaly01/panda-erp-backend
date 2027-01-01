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

class Doctor extends Model
{
    use HasFactory, SoftDeletes;

    public const PHOTO_DIRECTORY = 'clinic/doctor-photos';

    protected $table = 'clinic_doctors';

    protected $fillable = [
        'user_id',
        'specialty_id',
        'license_number',
        'title',
        'bio',
        'avatar_path',
        'default_consultation_minutes',
        'return_consultation_minutes',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'user_id'                      => 'integer',
            'specialty_id'                 => 'integer',
            'default_consultation_minutes' => 'integer',
            'return_consultation_minutes'  => 'integer',
            'is_active'                    => 'boolean',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** مسار الصورة بعد عنوان الـ API: كل تطبيق يعرف عنوان خادمه، فلا يعتمد على إعداد التخزين العام. */
    public function photoPath(): ?string
    {
        return $this->avatar_path !== null ? 'clinic/doctor-photos/' . basename($this->avatar_path) : null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function specialty(): BelongsTo
    {
        return $this->belongsTo(Specialty::class, 'specialty_id');
    }

    public function medicalCenters(): BelongsToMany
    {
        return $this->belongsToMany(MedicalCenter::class, 'clinic_center_doctor', 'doctor_id', 'medical_center_id')
            ->withPivot(['id', 'room_number', 'consultation_minutes', 'max_daily_bookings', 'is_active'])
            ->wherePivotNull('deleted_at')
            ->withTimestamps();
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(DoctorSchedule::class, 'doctor_id');
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(ClinicShift::class, 'doctor_id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class, 'doctor_id');
    }

    public function medicalRecords(): HasMany
    {
        return $this->hasMany(MedicalRecord::class, 'doctor_id');
    }
}