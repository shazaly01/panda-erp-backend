<?php

declare(strict_types=1);

namespace App\Modules\Studies\Models;

use Illuminate\Database\Eloquent\Model;

class DollarRate extends Model
{
    protected $table = 'std_dollar_rates';

    protected $fillable = ['rate', 'rate_date', 'source', 'created_by'];

    protected function casts(): array
    {
        return [
            'rate'      => 'decimal:4',
            'rate_date' => 'date',
        ];
    }
}
