<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Resources;

use App\Modules\Studies\Models\Broadcast;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BroadcastResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'title'        => $this->title,
            'body'         => $this->body,
            'study_id'     => $this->study_id,
            'study_name'   => $this->whenLoaded('study', fn () => $this->study?->name),
            'region_id'    => $this->region_id,
            'region_name'  => $this->whenLoaded('region', fn () => $this->region?->name ?? 'كل الولايات'),
            'status'       => $this->status,
            'status_label' => $this->status === Broadcast::SENT ? 'أُرسل' : 'ينتظر الإرسال',
            'sent_count'   => $this->sent_count,
            'failed_count' => $this->failed_count,
            'sent_at'      => $this->sent_at?->toDateTimeString(),
            'created_at'   => $this->created_at?->toDateTimeString(),
        ];
    }
}
