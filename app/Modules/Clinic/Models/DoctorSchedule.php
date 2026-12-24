<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class DoctorSchedule extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'clinic_doctor_schedules';

    protected $fillable = [
        'medical_center_id',
        'doctor_id',
        'day_of_week',
        'shift_label',
        'start_time',
        'end_time',
        'max_bookings',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'medical_center_id' => 'integer',
            'doctor_id'         => 'integer',
            'day_of_week'       => 'integer',
            'max_bookings'      => 'integer',
            'is_active'         => 'boolean',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeForDay(Builder $query, int $dayOfWeek): Builder
    {
        return $query->where('day_of_week', $dayOfWeek);
    }

    public function hasEndedOn(string $date): bool
    {
        return Carbon::parse($date . ' ' . $this->end_time)->lessThanOrEqualTo(now());
    }

    public function dayName(): string
    {
        return match ($this->day_of_week) {
            0 => 'الأحد',
            1 => 'الإثنين',
            2 => 'الثلاثاء',
            3 => 'الأربعاء',
            4 => 'الخميس',
            5 => 'الجمعة',
            6 => 'السبت',
            default => '',
        };
    }

    public function medicalCenter(): BelongsTo
    {
        return $this->belongsTo(MedicalCenter::class, 'medical_center_id');
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(ClinicShift::class, 'schedule_id');
    }
}