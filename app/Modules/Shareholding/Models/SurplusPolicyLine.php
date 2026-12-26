<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Models;

use App\Modules\Accounting\Models\Account;
use App\Modules\Shareholding\Enums\SurplusLineType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SurplusPolicyLine extends Model
{
    protected $table = 'shr_surplus_policy_lines';

    protected $fillable = ['policy_id', 'name', 'type', 'percent', 'account_id', 'sort_order'];

    protected function casts(): array
    {
        return [
            'type'       => SurplusLineType::class,
            'percent'    => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class)->withTrashed();
    }
}
