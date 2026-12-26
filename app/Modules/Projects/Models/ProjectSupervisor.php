<?php

declare(strict_types=1);

namespace App\Modules\Projects\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectSupervisor extends Model
{
    protected $table = 'prj_supervisors';

    protected $fillable = ['project_id', 'party_type', 'party_id', 'share_percent'];

    protected function casts(): array
    {
        return [
            'party_id'      => 'integer',
            'share_percent' => 'decimal:2',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
