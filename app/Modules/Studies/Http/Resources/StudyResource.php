<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Resources;

use App\Modules\Studies\Models\StudyItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * الدراسة للتحرير: بنفس شكل ما يُرسل عند الحفظ
 */
class StudyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'name'             => $this->name,
            'category'         => $this->category?->value,
            'category_label'   => $this->category?->label(),
            'summary'          => $this->summary,
            'description'      => $this->description,
            'image_url'        => $this->resource->imageUrl(),
            'status'           => $this->status->value,
            'status_label'     => $this->status->label(),
            'cycle_name'       => $this->cycle_name,
            'cycle_days'       => $this->cycle_days,
            'setup_days'       => $this->setup_days,
            'reserve_percent'  => (float) $this->reserve_percent,
            'reviewed_by_name' => $this->reviewed_by_name,
            'reviewed_at'      => $this->reviewed_at?->toDateString(),
            'sort_order'       => $this->sort_order,
            'published_at'     => $this->published_at?->toDateTimeString(),
            'region_ids'       => $this->whenLoaded('regions', fn () => $this->regions->pluck('id')),
            'sizes'            => $this->whenLoaded('sizes', fn () => $this->sizes->map->only(['id', 'name'])->values()),
            'steps'            => $this->whenLoaded('steps', fn () => $this->steps->map(fn ($step): array => [
                'title'         => $step->title,
                'details'       => $step->details,
                'phase'         => $step->phase->value,
                'start_day'     => $step->start_day,
                'duration_days' => $step->duration_days,
            ])->values()),
            'items'            => $this->whenLoaded('items', fn () => $this->items->map(fn (StudyItem $item): array => [
                'item_id'         => $item->item_id,
                'name'            => $item->item->name,
                'unit'            => $item->item->unit,
                'section'         => $item->section->value,
                'step'            => $this->stepIndex($item->step_id),
                'upfront_percent' => (float) $item->upfront_percent,
                'note'            => $item->note,
                'quantities'      => $this->sizes->map(fn ($size): ?float => $item->quantityFor($size->id))->values(),
            ])->values()),
            'scenarios'        => $this->whenLoaded('scenarios', fn () => $this->scenarios->map(fn ($scenario): array => [
                'type'                => $scenario->type->value,
                'label'               => $scenario->type->label(),
                'output_loss_percent' => (float) $scenario->output_loss_percent,
                'sale_price_percent'  => (float) $scenario->sale_price_percent,
                'cost_percent'        => (float) $scenario->cost_percent,
                'note'                => $scenario->note,
            ])->values()),
            'risks'            => $this->whenLoaded('risks', fn () => $this->risks->map->only(['title', 'impact', 'prevention'])->values()),
            'created_at'       => $this->created_at?->toDateTimeString(),
            'updated_at'       => $this->updated_at?->toDateTimeString(),
        ];
    }

    protected function stepIndex(?int $stepId): ?int
    {
        $index = $stepId !== null ? $this->steps->pluck('id')->search($stepId) : false;

        return $index === false ? null : $index;
    }
}
