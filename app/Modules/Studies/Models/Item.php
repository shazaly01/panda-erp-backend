<?php

declare(strict_types=1);

namespace App\Modules\Studies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * بند يُسعَّر مرة واحدة ويُستخدم في كل الدراسات
 */
class Item extends Model
{
    use SoftDeletes;

    protected $table = 'std_items';

    protected $fillable = ['name', 'unit', 'follows_dollar', 'valid_days', 'notes'];

    protected function casts(): array
    {
        return [
            'follows_dollar' => 'boolean',
            'valid_days'     => 'integer',
        ];
    }

    public function prices(): HasMany
    {
        return $this->hasMany(Price::class);
    }

    public function studyItems(): HasMany
    {
        return $this->hasMany(StudyItem::class);
    }
}
