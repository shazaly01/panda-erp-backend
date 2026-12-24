<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Models;

use App\Models\User;
use App\Modules\Clinic\Enums\ShiftStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ClinicShift extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'clinic_shifts';

    protected $fillable = [
        'medical_center_id',
        'doctor_id',
        'schedule_id',
        'shift_date',
        'shift_label',
        'scheduled_start_time',
        'scheduled_end_time',
        'status',
        'actual_start_time',
        'actual_end_time',
        'opened_by_user_id',
        'closed_by_user_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'medical_center_id' => 'integer',
            'doctor_id'         => 'integer',
            'schedule_id'       => 'integer',
            'shift_date'        => 'date',
            'status'            => ShiftStatus::class,
            'actual_start_time' => 'datetime',
            'actual_end_time'   => 'datetime',
            'opened_by_user_id' => 'integer',
            'closed_by_user_id' => 'integer',
        ];
    }

    public function scopeForDate(Builder $query, string $date): Builder
    {
        return $query->whereDate('shift_date', $date);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', [
            ShiftStatus::SCHEDULED->value,
            ShiftStatus::ACTIVE->value,
            ShiftStatus::PAUSED->value,
        ]);
    }

    /**
     * ورديات فترة دوام محددة: المرتبطة بها صراحةً، أو المنشأة يدوياً بلا ربط ويتداخل وقتها معها.
     */
    public function scopeForSchedule(Builder $query, DoctorSchedule $schedule): Builder
    {
        return $query
            ->where('medical_center_id', $schedule->medical_center_id)
            ->where('doctor_id', $schedule->doctor_id)
            ->where(function (Builder $q) use ($schedule): void {
                $q->where('schedule_id', $schedule->id)
                    ->orWhere(function (Builder $manual) use ($schedule): void {
                        $manual->whereNull('schedule_id')
                            ->where('scheduled_start_time', '<', $schedule->end_time)
                            ->where('scheduled_end_time', '>', $schedule->start_time);
                    });
            });
    }

    public function medicalCenter(): BelongsTo
    {
        return $this->belongsTo(MedicalCenter::class, 'medical_center_id');
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(DoctorSchedule::class, 'schedule_id');
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by_user_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class, 'clinic_shift_id');
    }
}