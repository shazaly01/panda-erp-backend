<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Resources;

use App\Modules\Accounting\Services\Subledger\PartyRegistry;
use App\Modules\Projects\Models\ProjectSupervisor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProjectResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                  => $this->id,
            'code'                => $this->whenLoaded('costCenter', fn () => $this->costCenter->code),
            'name'                => $this->whenLoaded('costCenter', fn () => $this->costCenter->name),
            'cost_center_id'      => $this->cost_center_id,
            'status'              => $this->status->value,
            'status_label'        => $this->status->label(),
            'funding_type'        => $this->funding_type->value,
            'funding_type_label'  => $this->funding_type->label(),
            'supervisors_percent' => (float) $this->supervisors_percent,
            'opening_loss'        => (float) $this->opening_loss,
            'start_date'          => $this->start_date?->toDateString(),
            'end_date'            => $this->end_date?->toDateString(),
            'notes'               => $this->notes,
            'supervisors'         => $this->whenLoaded('supervisors', fn () => $this->supervisors->map(function (ProjectSupervisor $supervisor): array {
                $party = PartyRegistry::find($supervisor->party_type, $supervisor->party_id);

                return [
                    'party_type'    => PartyRegistry::keyOf($supervisor->party_type),
                    'party_id'      => $supervisor->party_id,
                    'name'          => $party ? PartyRegistry::describe($party)['name'] : "#{$supervisor->party_id}",
                    'share_percent' => (float) $supervisor->share_percent,
                ];
            })),
            'settlements'         => ProjectSettlementResource::collection($this->whenLoaded('settlements')),
            'created_at'          => $this->created_at?->toDateTimeString(),
            'updated_at'          => $this->updated_at?->toDateTimeString(),
        ];
    }
}
