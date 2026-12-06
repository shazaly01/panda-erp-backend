<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CategoryResource extends JsonResource
{
    /**
     * تحويل الكائن إلى مصفوفة قابلة للعرض عبر الـ API
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'name' => $this->name,
            'code' => $this->code,
            'description' => $this->description,
            'image_url' => $this->relationLoaded('image') ? $this->image?->url : null,
            'image' => $this->whenLoaded('image', function () {
                if (! $this->image) {
                    return null;
                }

                return [
                    'id' => $this->image->id,
                    'name' => $this->image->name,
                    'url' => $this->image->url,
                    'file_size' => $this->image->file_size,
                    'extension' => $this->image->extension,
                ];
            }),
            'full_path' => $this->full_path,
            'is_active' => (bool) $this->is_active,
            'parent' => new self($this->whenLoaded('parent')),
            'children' => self::collection($this->whenLoaded('children')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}