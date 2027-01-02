<?php

declare(strict_types=1);

namespace App\Modules\Studies\Models;

use App\Modules\Studies\Enums\StudyCategory;
use App\Modules\Studies\Enums\StudyStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * قالب عام لمشروع. التنفيذ الحقيقي مشروع في موديول المشاريع يرتبط به عبر StudyProjectLink
 */
class Study extends Model
{
    use SoftDeletes;

    public const PHOTO_DIRECTORY = 'studies/photos';

    /** كل ما يلزم لحساب الدراسة وعرضها */
    public const FULL = ['regions', 'sizes', 'steps', 'items.item', 'items.sizes', 'scenarios', 'risks'];

    protected $table = 'std_studies';

    protected $fillable = [
        'name',
        'category',
        'summary',
        'description',
        'image_path',
        'status',
        'cycle_name',
        'cycle_days',
        'setup_days',
        'reserve_percent',
        'reviewed_by_name',
        'reviewed_at',
        'sort_order',
        'published_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'category'        => StudyCategory::class,
            'status'          => StudyStatus::class,
            'cycle_days'      => 'integer',
            'setup_days'      => 'integer',
            'reserve_percent' => 'decimal:2',
            'reviewed_at'     => 'date',
            'sort_order'      => 'integer',
            'published_at'    => 'datetime',
        ];
    }

    public function regions(): BelongsToMany
    {
        return $this->belongsToMany(Region::class, 'std_study_regions', 'study_id', 'region_id')->orderBy('sort_order')->orderBy('std_regions.id');
    }

    public function sizes(): HasMany
    {
        return $this->hasMany(StudySize::class)->orderBy('sort_order')->orderBy('id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(StudyStep::class)->orderBy('sort_order')->orderBy('id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StudyItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function scenarios(): HasMany
    {
        return $this->hasMany(StudyScenario::class)->orderBy('id');
    }

    public function risks(): HasMany
    {
        return $this->hasMany(StudyRisk::class)->orderBy('sort_order')->orderBy('id');
    }

    public function projectLinks(): HasMany
    {
        return $this->hasMany(StudyProjectLink::class)->latest('id');
    }

    /** مسار دون نطاق، فيعمل خلف أي عنوان للخادم */
    public function imageUrl(): ?string
    {
        return $this->image_path ? '/api/studies-app/photos/' . basename($this->image_path) : null;
    }
}
