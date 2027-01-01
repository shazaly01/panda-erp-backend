<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** إجابة سؤال واحد في كرت زيارة. القيمة نص، إلا حالة الحمل: {status, lmp, is_approximate}. */
class VisitAnswer extends Model
{
    protected $table = 'clinic_visit_answers';

    protected $fillable = [
        'visit_id',
        'specialty_field_id',
        'value',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'visit_id'           => 'integer',
            'specialty_field_id' => 'integer',
            'value'              => 'json',
            'updated_by_user_id' => 'integer',
        ];
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class, 'visit_id');
    }

    /** السؤال المحذوف من الكرت يبقى اسمه ظاهراً في الزيارات القديمة. */
    public function field(): BelongsTo
    {
        return $this->belongsTo(SpecialtyField::class, 'specialty_field_id')->withTrashed();
    }
}
