<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Models;

use App\Modules\Accounting\Models\Account;
use App\Modules\Shareholding\Enums\SurplusLineType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SurplusDistributionLine extends Model
{
    protected $table = 'shr_distribution_lines';

    protected $fillable = ['distribution_id', 'name', 'type', 'percent', 'amount', 'account_id', 'sort_order'];

    protected function casts(): array
    {
        return [
            'type'    => SurplusLineType::class,
            'percent' => 'decimal:2',
            'amount'  => 'decimal:2',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class)->withTrashed();
    }
}
