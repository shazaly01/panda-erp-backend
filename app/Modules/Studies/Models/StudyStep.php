<?php

declare(strict_types=1);

namespace App\Modules\Studies\Models;

use App\Modules\Studies\Enums\StepPhase;
use Illuminate\Database\Eloquent\Model;

class StudyStep extends Model
{
    public $timestamps = false;

    protected $table = 'std_study_steps';

    protected $fillable = ['study_id', 'title', 'details', 'phase', 'start_day', 'duration_days', 'sort_order'];

    protected function casts(): array
    {
        return [
            'phase'         => StepPhase::class,
            'start_day'     => 'integer',
            'duration_days' => 'integer',
            'sort_order'    => 'integer',
        ];
    }
}
