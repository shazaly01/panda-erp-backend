<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatientDevice extends Model
{
    protected $table = 'clinic_patient_devices';

    protected $fillable = [
        'patient_account_id',
        'access_token_id',
        'fcm_token',
        'platform',
        'app_version',
        'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'patient_account_id' => 'integer',
            'access_token_id'    => 'integer',
            'last_seen_at'       => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PatientAccount::class, 'patient_account_id');
    }
}
