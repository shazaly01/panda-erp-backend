<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Resources;

use App\Modules\Accounting\Services\Subledger\PartyRegistry;
use App\Modules\Projects\Models\ProjectSettlementLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProjectSettlementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                       => $this->id,
            'project_id'               => $this->project_id,
            'project_name'             => $this->whenLoaded('project', fn () => $this->project->costCenter->name),
            'fiscal_year_id'           => $this->fiscal_year_id,
            'fiscal_year_name'         => $this->whenLoaded('fiscalYear', fn () => $this->fiscalYear->name),
            'status'                   => $this->status->value,
            'status_label'             => $this->status->label(),
            'profit'                   => (float) $this->profit,
            'prior_adjustments'        => (float) $this->prior_adjustments,
            'prior_adjustment_details' => $this->prior_adjustment_details ?? [],
            'loss_brought_forward'     => (float) $this->loss_brought_forward,
            'base_amount'              => (float) $this->base_amount,
            'supervisors_percent'      => (float) $this->supervisors_percent,
            'supervisors_amount'       => (float) $this->supervisors_amount,
            'loss_carried_forward'     => (float) $this->loss_carried_forward,
            'journal_entry_id'         => $this->journal_entry_id,
            'reversal_entry_id'        => $this->reversal_entry_id,
            'approved_at'              => $this->approved_at?->toDateTimeString(),
            'cancel_reason'            => $this->cancel_reason,
            'lines'                    => $this->whenLoaded('lines', fn () => $this->lines->map(function (ProjectSettlementLine $line): array {
                $party = PartyRegistry::find($line->party_type, $line->party_id);

                return [
                    'party_type'    => PartyRegistry::keyOf($line->party_type),
                    'party_id'      => $line->party_id,
                    'name'          => $party ? PartyRegistry::describe($party)['name'] : "#{$line->party_id}",
                    'share_percent' => (float) $line->share_percent,
                    'amount'        => (float) $line->amount,
                ];
            })),
        ];
    }
}
