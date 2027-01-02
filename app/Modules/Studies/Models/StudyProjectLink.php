<?php

declare(strict_types=1);

namespace App\Modules\Studies\Models;

use App\Modules\Accounting\Models\Budget;
use App\Modules\Projects\Models\Project;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * مشروع بدأ من دراسة، ومعه نسخة من أرقامها يوم بدايته
 */
class StudyProjectLink extends Model
{
    protected $table = 'std_project_links';

    protected $fillable = ['study_id', 'project_id', 'budget_id', 'snapshot', 'created_by'];

    protected function casts(): array
    {
        return [
            'study_id'   => 'integer',
            'project_id' => 'integer',
            'budget_id'  => 'integer',
            'snapshot'   => 'array',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class);
    }
}
