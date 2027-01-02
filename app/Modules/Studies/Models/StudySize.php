<?php

declare(strict_types=1);

namespace App\Modules\Studies\Models;

use Illuminate\Database\Eloquent\Model;

class StudySize extends Model
{
    protected $table = 'std_study_sizes';

    protected $fillable = ['study_id', 'name', 'sort_order'];

    protected function casts(): array
    {
        return ['study_id' => 'integer', 'sort_order' => 'integer'];
    }
}
