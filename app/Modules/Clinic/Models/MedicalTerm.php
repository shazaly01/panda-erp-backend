<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Models;

use App\Modules\Clinic\Enums\MedicalTermCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** خيار في قائمة: شكوى أو تشخيص أو مرض مزمن أو خيار سؤال في الكرت. */
class MedicalTerm extends Model
{
    use SoftDeletes;

    protected $table = 'clinic_medical_terms';

    protected $fillable = [
        'specialty_id',
        'specialty_field_id',
        'category',
        'name',
        'keywords',
        'has_side',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'specialty_id'       => 'integer',
            'specialty_field_id' => 'integer',
            'category'           => MedicalTermCategory::class,
            'has_side'           => 'boolean',
            'usage_count'        => 'integer',
            'created_by_user_id' => 'integer',
        ];
    }

    /** الأكثر استخداماً أولاً، فيجد الطبيب ما يكرره ظاهراً دون بحث. */
    public function scopeMostUsed(Builder $query): Builder
    {
        return $query->orderByDesc('usage_count')->orderBy('id');
    }

    public function scopeInList(Builder $query, MedicalTermCategory $category, ?int $specialtyId, ?int $fieldId = null): Builder
    {
        return $query->where('category', $category->value)
            ->where('specialty_id', $specialtyId)
            ->where('specialty_field_id', $fieldId);
    }
}
