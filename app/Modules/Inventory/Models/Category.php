<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Models;

use App\Enums\DocumentType;
use App\Models\Document;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Category extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'inventory_categories';

    protected $fillable = [
        'parent_id',
        'name',
        'code',
        'description',
        'is_active',
    ];

    protected $casts = [
        'parent_id' => 'integer',
        'is_active' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /**
     * التصنيف الأب (في حالة التصنيفات الشجرية)
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * التصنيف الأب وأجداده بشكل تكراري تصاعدي
     */
    public function parentRecursive(): BelongsTo
    {
        return $this->parent()->with('parentRecursive');
    }

    /**
     * التصنيفات الفرعية المباشرة
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * التصنيفات الفرعية وأحفادها بشكل تكراري تنازلي
     */
    public function childrenRecursive(): HasMany
    {
        return $this->children()->with('childrenRecursive');
    }

    /**
     * المنتجات التابعة لهذا التصنيف
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'category_id');
    }

    /**
     * جميع المستندات والصور المؤرشفة لهذا التصنيف
     */
    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    /**
     * الصورة الرئيسية المعتمدة للتصنيف
     */
    public function image(): MorphOne
    {
        return $this->morphOne(Document::class, 'documentable')
            ->where('document_type', DocumentType::CATEGORY_IMAGE->value)
            ->latest('id');
    }

    /**
     * جلب معرّفات التصنيفات المحددة مضافاً إليها جميع تصنيفاتها الفرعية باستعلام واحد
     *
     * @param  array<int, int|string>  $categoryIds
     * @return array<int, int>
     */
    public static function getDescendantIds(array $categoryIds): array
    {
        $seedIds = array_values(array_unique(array_filter(
            array_map('intval', $categoryIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($seedIds === []) {
            return [];
        }

        $rows = static::query()
            ->select(['id', 'parent_id'])
            ->get();

        $childrenMap = [];
        foreach ($rows as $row) {
            if ($row->parent_id !== null) {
                $childrenMap[(int) $row->parent_id][] = (int) $row->id;
            }
        }

        $visited = [];
        $queue = $seedIds;

        while ($queue !== []) {
            $currentId = array_shift($queue);

            if (isset($visited[$currentId])) {
                continue;
            }

            $visited[$currentId] = true;

            foreach ($childrenMap[$currentId] ?? [] as $childId) {
                if (! isset($visited[$childId])) {
                    $queue[] = $childId;
                }
            }
        }

        return array_map('intval', array_keys($visited));
    }

    /**
     * الحصول على المسار الهرمي الكامل للتصنيف (مثال: رئيسي > فرعي > طرفي)
     * مع حماية ضد أي حلقة مفرغة محتملة في قاعدة البيانات
     */
    public function getFullPathAttribute(): string
    {
        $segments = [$this->name];
        $visited = $this->id !== null ? [(int) $this->id => true] : [];
        $current = $this;

        while ($current->parent_id !== null) {
            if (isset($visited[(int) $current->parent_id])) {
                break;
            }

            if ($current->relationLoaded('parent') && $current->parent !== null) {
                $current = $current->parent;
            } else {
                $current = $current->parent()->first();
            }

            if ($current === null) {
                break;
            }

            $visited[(int) $current->id] = true;
            array_unshift($segments, $current->name);
        }

        return implode(' > ', $segments);
    }
}