<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CustodyCategory extends Model
{
    use SoftDeletes;

    protected $table = 'hr_custody_categories';

    protected $fillable = [
        'name',
        'code',
        'description',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function custodies(): HasMany
    {
        return $this->hasMany(Custody::class, 'category_id');
    }
}
