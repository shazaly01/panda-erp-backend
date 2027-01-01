<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Models;

use App\Modules\Clinic\Enums\CardFieldFiller;
use App\Modules\Clinic\Enums\CardFieldType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** سؤال في كرت التخصص. */
class SpecialtyField extends Model
{
    use SoftDeletes;

    protected $table = 'clinic_specialty_fields';

    protected $fillable = [
        'specialty_id',
        'label',
        'english_label',
        'type',
        'filled_by',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'specialty_id' => 'integer',
            'type'         => CardFieldType::class,
            'filled_by'    => CardFieldFiller::class,
            'sort_order'   => 'integer',
        ];
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    public function specialty(): BelongsTo
    {
        return $this->belongsTo(Specialty::class, 'specialty_id');
    }

    public function terms(): HasMany
    {
        return $this->hasMany(MedicalTerm::class, 'specialty_field_id');
    }
}
