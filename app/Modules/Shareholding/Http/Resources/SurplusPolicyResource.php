<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Resources;

use App\Modules\Shareholding\Models\SurplusPolicyLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SurplusPolicyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                  => $this->id,
            'name'                => $this->name,
            'effective_from'      => $this->effective_from->toDateString(),
            'decision_ref'        => $this->decision_ref,
            'decision_date'       => $this->decision_date?->toDateString(),
            'members_percent'     => (float) $this->members_percent,
            'notes'               => $this->notes,
            'distributions_count' => $this->whenCounted('distributions'),
            'lines'               => $this->whenLoaded('lines', fn () => $this->lines->map(fn (SurplusPolicyLine $line): array => [
                'id'           => $line->id,
                'name'         => $line->name,
                'type'         => $line->type->value,
                'percent'      => (float) $line->percent,
                'account_id'   => $line->account_id,
                'account_name' => $line->account ? "{$line->account->code} - {$line->account->name}" : null,
            ])),
            'created_at'          => $this->created_at?->toDateTimeString(),
        ];
    }
}
