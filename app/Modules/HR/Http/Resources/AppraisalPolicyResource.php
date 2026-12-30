<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AppraisalPolicyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'is_configured'        => $this->resource->exists, // خطأ يعني أن القيم مقترحة ولم تُحفظ بعد
            'supervisor_weight'    => $this->supervisor_weight,
            'system_weight'        => $this->system_weight,
            'manager_weight'       => $this->manager_weight,
            'supervisor_frequency' => $this->supervisor_frequency,
            'manager_points'       => $this->manager_points,
            'uses_attendance'      => $this->uses_attendance,
            'uses_penalties'       => $this->uses_penalties,
            'late_deduction'       => $this->late_deduction,
            'absence_deduction'    => $this->absence_deduction,
            'warning_deduction'    => $this->warning_deduction,
            'penalty_deduction'    => $this->penalty_deduction,
        ];
    }
}
