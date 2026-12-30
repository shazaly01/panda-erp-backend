<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Services;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Services\MappedAccountInstaller;
use App\Modules\Kitchen\Models\Cook;
use App\Modules\Kitchen\Models\KitchenSection;
use App\Modules\Kitchen\Models\KitchenSectionItem;
use App\Modules\Purchasing\Models\PurchaseIssue;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class KitchenSectionService
{
    public function __construct(
        protected MappedAccountInstaller $accounts,
        protected KitchenLedger $ledger
    ) {}

    public function create(array $data, ?int $userId): KitchenSection
    {
        return DB::transaction(function () use ($data, $userId): KitchenSection {
            $section = KitchenSection::create([
                'is_active'         => true,
                'show_expected'     => false,
                'tolerance_percent' => 0,
                ...$this->header($data),
                'expense_account_id' => $data['expense_account_id'] ?? $this->createExpenseAccount($data['name']),
                'created_by'         => $userId,
                'updated_by'         => $userId,
            ]);

            $this->syncItems($section, $data);

            return $section;
        });
    }

    public function update(KitchenSection $section, array $data, ?int $userId): KitchenSection
    {
        return DB::transaction(function () use ($section, $data, $userId): KitchenSection {
            $this->ledger->lock([$section->id]);

            $center = $data['cost_center_id'] ?? null;
            if ($center !== null && (int) $center !== $section->cost_center_id && $this->isUsed($section)) {
                throw ValidationException::withMessages(['cost_center_id' => ['القسم عليه حركات، فلا يتغير مركز تكلفته. أوقفه وأضف قسماً جديداً.']]);
            }

            if (! ($data['is_active'] ?? true) &&$this->ledger->openShift($section->id) !== null) {
                throw ValidationException::withMessages(['is_active' => ['القسم فيه طباخ مستلم. أنهِ عمله أولاً ثم أوقف القسم.']]);
            }

            $section->update([
                ...$this->header($data),
                ...(! empty($data['expense_account_id']) ? ['expense_account_id' => $data['expense_account_id']] : []),
                'updated_by' => $userId,
            ]);

            $this->syncItems($section, $data);

            return $section;
        });
    }

    public function delete(KitchenSection $section): void
    {
        DB::transaction(function () use ($section): void {
            $this->ledger->lock([$section->id]);

            if ($this->isUsed($section)) {
                throw ValidationException::withMessages(['section' => ['القسم عليه حركات فلا يُحذف. يمكنك إيقافه.']]);
            }

            Cook::query()->where('section_id', $section->id)->update(['section_id' => null]);
            $section->items()->delete();
            $section->delete();
        });
    }

    protected function isUsed(KitchenSection $section): bool
    {
        return $section->shifts()->exists()
            || $section->movements()->exists()
            || PurchaseIssue::query()->where('kitchen_section_id', $section->id)->exists();
    }

    protected function header(array $data): array
    {
        return array_intersect_key($data, array_flip(['name', 'cost_center_id', 'tolerance_percent', 'show_expected', 'is_active', 'notes']));
    }

    protected function createExpenseAccount(string $sectionName): int
    {
        return $this->accounts->createUnder((string) config('kitchen.expense_parent_code'), [
            'name'        => "مواد خام {$sectionName}",
            'type'        => AccountType::EXPENSE,
            'nature'      => AccountNature::Debit,
            'description' => 'المواد المصروفة لقسم المطبخ',
        ])->id;
    }

    protected function syncItems(KitchenSection $section, array $data): void
    {
        if (array_key_exists('sell_category_ids', $data) || array_key_exists('sell_product_ids', $data)) {
            $categories = array_values(array_unique($data['sell_category_ids'] ?? []));
            $products = array_values(array_unique($data['sell_product_ids'] ?? []));
            $this->assertNotTaken($section, $categories, $products);

            $section->items()->where('role', KitchenSectionItem::ROLE_SELL)->delete();
            foreach ($categories as $id) {
                $section->items()->create(['role' => KitchenSectionItem::ROLE_SELL, 'category_id' => $id]);
            }
            foreach ($products as $id) {
                $section->items()->create(['role' => KitchenSectionItem::ROLE_SELL, 'product_id' => $id]);
            }
        }

        if (array_key_exists('count_items', $data)) {
            $section->items()->where('role', KitchenSectionItem::ROLE_COUNT)->delete();
            foreach (collect($data['count_items'] ?? [])->unique('product_id') as $item) {
                $section->items()->create([
                    'role'            => KitchenSectionItem::ROLE_COUNT,
                    'product_id'      => $item['product_id'],
                    'product_unit_id' => $item['product_unit_id'] ?? null,
                ]);
            }
        }
    }

    /**
     * التصنيف أو الصنف يتبع قسماً واحداً في المطعم الواحد، وإلا لم يُعرف ممن يُخصم
     */
    protected function assertNotTaken(KitchenSection $section, array $categoryIds, array $productIds): void
    {
        $taken = KitchenSectionItem::query()
            ->with(['section', 'category', 'product'])
            ->where('role', KitchenSectionItem::ROLE_SELL)
            ->where('section_id', '!=', $section->id)
            ->whereHas('section', fn ($q) => $q->where('cost_center_id', $section->cost_center_id))
            ->where(fn ($q) => $q->whereIn('category_id', $categoryIds)->orWhereIn('product_id', $productIds))
            ->first();

        if ($taken !== null) {
            $name = $taken->category?->name ?? $taken->product?->name;

            throw ValidationException::withMessages([
                $taken->category_id !== null ? 'sell_category_ids' : 'sell_product_ids' => ["({$name}) تابع لقسم ({$taken->section->name}) في نفس المطعم."],
            ]);
        }
    }
}
