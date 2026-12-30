<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use App\Models\User;
use App\Modules\HR\Enums\AppraisalGrade;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * تقييم المشرف لموظف في يوم واحد
 */
class DailyRating extends Model
{
    protected $table = 'hr_daily_ratings';

    protected $fillable = ['employee_id', 'date', 'grade', 'note', 'rated_by'];

    protected $casts = [
        'date'  => 'date:Y-m-d',
        'grade' => AppraisalGrade::class,
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function rater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rated_by');
    }
}
