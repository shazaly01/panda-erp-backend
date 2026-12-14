<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\HR\Models\CustodyCategory;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;

class CustodyCategoryService
{
    public function paginate(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = CustodyCategory::query()->withCount('custodies');

        if (! empty($filters['search'])) {
            $search = (string) $filters['search'];
            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        return $query->orderBy('name')->paginate($perPage);
    }

    /**
     * @return Collection<int, CustodyCategory>
     */
    public function listActive(): Collection
    {
        return CustodyCategory::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    public function create(array $data): CustodyCategory
    {
        return CustodyCategory::create([
            'name' => $data['name'],
            'code' => $data['code'] ?? null,
            'description' => $data['description'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);
    }

    public function update(CustodyCategory $category, array $data): CustodyCategory
    {
        $category->update([
            'name' => $data['name'] ?? $category->name,
            'code' => array_key_exists('code', $data) ? $data['code'] : $category->code,
            'description' => array_key_exists('description', $data) ? $data['description'] : $category->description,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $category->is_active,
        ]);

        return $category->refresh();
    }

    public function delete(CustodyCategory $category): bool
    {
        if ($category->custodies()->exists()) {
            throw new RuntimeException('لا يمكن حذف هذا التصنيف لوجود عهد مرتبطة به.');
        }

        return (bool) $category->delete();
    }
}
