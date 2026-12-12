<?php

declare(strict_types=1);

namespace App\Modules\Sales\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class PosTable extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'pos_tables';

    protected $fillable = [
        'pos_terminal_id',
        'name',
        'code',
        'section',
        'capacity',
        'sort_order',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'pos_terminal_id' => 'integer',
        'capacity' => 'integer',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    public function terminal(): BelongsTo
    {
        return $this->belongsTo(PosTerminal::class, 'pos_terminal_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(SalesInvoice::class, 'pos_table_id');
    }

    /**
     * الطلب المفتوح حالياً (مسودة) على هذه الطاولة كمصدر حقيقة وحيد لحالة الإشغال
     */
    public function activeOrder(): HasOne
    {
        return $this->hasOne(SalesInvoice::class, 'pos_table_id')
            ->where('status', 'draft')
            ->latest('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by')->withTrashed();
    }
}
