<?php

declare(strict_types=1);

namespace App\Modules\Studies\Models;

use Illuminate\Database\Eloquent\Model;

class StudyRisk extends Model
{
    public $timestamps = false;

    protected $table = 'std_study_risks';

    protected $fillable = ['study_id', 'title', 'impact', 'prevention', 'sort_order'];
}
