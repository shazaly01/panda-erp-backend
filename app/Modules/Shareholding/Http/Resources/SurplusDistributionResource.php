<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Resources;

use App\Modules\Shareholding\Models\SurplusDistributionLine;
use App\Modules\Shareholding\Models\SurplusDistributionMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SurplusDistributionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                       => $this->id,
            'number'                   => $this->number,
            'fiscal_year_id'           => $this->fiscal_year_id,
            'fiscal_year_name'         => $this->whenLoaded('fiscalYear', fn () => $this->fiscalYear->name),
            'fiscal_year_end'          => $this->whenLoaded('fiscalYear', fn () => $this->fiscalYear->end_date->toDateString()),
            'policy_id'                => $this->policy_id,
            'policy_name'              => $this->whenLoaded('policy', fn () => $this->policy->name),
            'status'                   => $this->status->value,
            'status_label'             => $this->status->label(),
            'net_profit'               => (float) $this->net_profit,
            'prior_adjustments'        => (float) $this->prior_adjustments,
            'prior_adjustment_details' => $this->prior_adjustment_details ?? [],
            'deficit_brought_forward'  => (float) $this->deficit_brought_forward,
            'surplus'                  => (float) $this->surplus,
            'members_amount'           => (float) $this->members_amount,
            'total_share_months'       => $this->total_share_months,
            'deficit_carried_forward'  => (float) $this->deficit_carried_forward,
            'decision_ref'             => $this->decision_ref,
            'decision_date'            => $this->decision_date?->toDateString(),
            'entry_date'               => $this->entry_date?->toDateString(),
            'journal_entry_id'         => $this->journal_entry_id,
            'reversal_entry_id'        => $this->reversal_entry_id,
            'approved_at'              => $this->approved_at?->toDateTimeString(),
            'cancel_reason'            => $this->cancel_reason,
            'lines'                    => $this->whenLoaded('lines', fn () => $this->lines->map(fn (SurplusDistributionLine $line): array => [
                'name'         => $line->name,
                'type'         => $line->type->value,
                'percent'      => $line->percent !== null ? (float) $line->percent : null,
                'amount'       => (float) $line->amount,
                'account_id'   => $line->account_id,
                'account_name' => $line->account ? "{$line->account->code} - {$line->account->name}" : null,
            ])),
            'members'                  => $this->whenLoaded('members', fn () => $this->members->map(fn (SurplusDistributionMember $row): array => [
                'member_id'     => $row->member_id,
                'member_number' => $row->member->member_number,
                'member_name'   => $row->member->name,
                'shares_at_end' => $row->shares_at_end,
                'share_months'  => $row->share_months,
                'amount'        => (float) $row->amount,
            ])),
            'created_at'               => $this->created_at?->toDateTimeString(),
        ];
    }
}
