<?php

declare(strict_types=1);

namespace App\Modules\Studies\Models;

use App\Modules\Studies\Enums\ScenarioType;
use Illuminate\Database\Eloquent\Model;

class StudyScenario extends Model
{
    public $timestamps = false;

    protected $table = 'std_study_scenarios';

    protected $fillable = ['study_id', 'type', 'output_loss_percent', 'sale_price_percent', 'cost_percent', 'note'];

    protected function casts(): array
    {
        return [
            'type'                => ScenarioType::class,
            'output_loss_percent' => 'decimal:2',
            'sale_price_percent'  => 'decimal:2',
            'cost_percent'        => 'decimal:2',
        ];
    }
}
