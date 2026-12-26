<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Resources;

use App\Modules\Shareholding\Enums\RequestStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MemberRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                  => $this->id,
            'number'              => $this->number,
            'type'                => $this->type->value,
            'type_label'          => $this->type->label(),
            'member_id'           => $this->member_id,
            'member_name'         => $this->whenLoaded('member', fn () => $this->member->name),
            'to_member_id'        => $this->to_member_id,
            'to_member_name'      => $this->whenLoaded('toMember', fn () => $this->toMember?->name),
            'shares_count'        => $this->shares_count,
            'request_date'        => $this->request_date->toDateString(),
            'reason'              => $this->reason,
            'status'              => $this->status->value,
            'status_label'        => $this->status->label(),
            'decision_due_date'   => $this->decision_due_date?->toDateString(),
            'is_overdue'          => $this->status === RequestStatus::Pending && $this->decision_due_date !== null && $this->decision_due_date->lt(today()),
            'decision_ref'        => $this->decision_ref,
            'decision_date'       => $this->decision_date?->toDateString(),
            'decision_notes'      => $this->decision_notes,
            'effective_date'      => $this->effective_date?->toDateString(),
            'paid_value'          => $this->paid_value !== null ? (float) $this->paid_value : null,
            'settlement_amount'   => $this->settlement_amount !== null ? (float) $this->settlement_amount : null,
            'settlement_due_date' => $this->settlement_due_date?->toDateString(),
            'journal_entry_id'    => $this->journal_entry_id,
            'created_at'          => $this->created_at?->toDateTimeString(),
        ];
    }
}
