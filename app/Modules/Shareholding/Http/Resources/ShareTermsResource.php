<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShareTermsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                    => $this->id,
            'effective_from'        => $this->effective_from->toDateString(),
            'share_value'           => (float) $this->share_value,
            'entry_fee'             => (float) $this->entry_fee,
            'max_ownership_percent' => $this->max_ownership_percent !== null ? (float) $this->max_ownership_percent : null,
            'decision_ref'          => $this->decision_ref,
            'decision_date'         => $this->decision_date?->toDateString(),
            'notes'                 => $this->notes,
            'subscriptions_count'   => $this->whenCounted('subscriptions'),
            'created_at'            => $this->created_at?->toDateTimeString(),
        ];
    }
}
