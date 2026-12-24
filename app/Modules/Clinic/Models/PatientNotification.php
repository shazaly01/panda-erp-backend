<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Models;

use Illuminate\Database\Eloquent\Model;

class PatientNotification extends Model
{
    public const PENDING = 'pending';
    public const SENT = 'sent';
    public const SKIPPED = 'skipped';

    protected $table = 'clinic_patient_notifications';

    protected $fillable = [
        'patient_account_id',
        'visit_id',
        'type',
        'dedupe_key',
        'status',
        'attempts',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'patient_account_id' => 'integer',
            'visit_id'           => 'integer',
            'attempts'           => 'integer',
            'sent_at'            => 'datetime',
        ];
    }
}
