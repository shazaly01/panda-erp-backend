<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * قيمة السهم ورسوم الدخول بتاريخ سريان: كل قرار سجل مستقل ولا يغيّر ما اشتُري قبله
 */
class ShareTerms extends Model
{
    use SoftDeletes;

    protected $table = 'shr_share_terms';

    protected $fillable = [
        'effective_from',
        'share_value',
        'entry_fee',
        'max_ownership_percent',
        'decision_ref',
        'decision_date',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'effective_from'        => 'date',
            'decision_date'         => 'date',
            'share_value'           => 'decimal:2',
            'entry_fee'             => 'decimal:2',
            'max_ownership_percent' => 'decimal:2',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(ShareSubscription::class, 'share_terms_id');
    }

    public static function effectiveOn(string $date): ?self
    {
        return static::query()
            ->whereDate('effective_from', '<=', $date)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }
}
