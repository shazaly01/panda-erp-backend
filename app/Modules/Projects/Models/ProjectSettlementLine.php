<?php

declare(strict_types=1);

namespace App\Modules\Projects\Models;

use Illuminate\Database\Eloquent\Model;

class ProjectSettlementLine extends Model
{
    protected $table = 'prj_settlement_lines';

    protected $fillable = ['settlement_id', 'party_type', 'party_id', 'share_percent', 'amount'];

    protected function casts(): array
    {
        return [
            'party_id'      => 'integer',
            'share_percent' => 'decimal:2',
            'amount'        => 'decimal:2',
        ];
    }
}
