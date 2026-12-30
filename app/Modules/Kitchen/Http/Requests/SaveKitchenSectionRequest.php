<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Http\Requests;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Inventory\Models\ProductUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveKitchenSectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'name'               => [$required, 'string', 'max:100'],
            'cost_center_id'     => [$required, 'integer', Rule::exists('cost_centers', 'id')->withoutTrashed()],
            // فارغ عند الإضافة: يُنشأ للقسم حساب «مواد خام»
            'expense_account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')
                ->where('type', AccountType::EXPENSE->value)->where('is_transactional', true)->withoutTrashed()],
            'tolerance_percent'  => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'show_expected'      => ['sometimes', 'boolean'],
            'is_active'          => ['sometimes', 'boolean'],
            'notes'              => ['nullable', 'string', 'max:2000'],

            'sell_category_ids'   => ['sometimes', 'array'],
            'sell_category_ids.*' => ['integer', Rule::exists('inventory_categories', 'id')->withoutTrashed()],
            'sell_product_ids'    => ['sometimes', 'array'],
            'sell_product_ids.*'  => ['integer', Rule::exists('inventory_products', 'id')->withoutTrashed()],

            'count_items'                   => ['sometimes', 'array'],
            'count_items.*.product_id'      => ['required', 'integer', Rule::exists('inventory_products', 'id')->withoutTrashed()],
            'count_items.*.product_unit_id' => ['nullable', 'integer', Rule::exists('inventory_product_units', 'id')->withoutTrashed()],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(fn (Validator $v) => self::assertUnitsBelong($v, 'count_items', $this->input('count_items')));
    }

    /**
     * الوحدة يجب أن تكون من وحدات المادة نفسها، وإلا حُسبت الكمية بمعامل مادة أخرى
     */
    public static function assertUnitsBelong(Validator $validator, string $key, mixed $rows): void
    {
        $rows = collect(is_array($rows) ? $rows : [])->filter(fn ($row): bool => is_array($row) && ! empty($row['product_unit_id']));
        $owners = ProductUnit::query()->whereIn('id', $rows->pluck('product_unit_id'))->pluck('product_id', 'id');

        foreach ($rows as $index => $row) {
            if ((int) ($owners[$row['product_unit_id']] ?? 0) !== (int) ($row['product_id'] ?? 0)) {
                $validator->errors()->add("{$key}.{$index}.product_unit_id", 'الوحدة المختارة لا تخص هذه المادة.');
            }
        }
    }

    public function attributes(): array
    {
        return [
            'name'                     => 'اسم القسم',
            'cost_center_id'           => 'مركز التكلفة',
            'expense_account_id'       => 'حساب المواد الخام',
            'tolerance_percent'        => 'نسبة السماح',
            'sell_category_ids'        => 'التصنيفات',
            'sell_product_ids'         => 'الأصناف',
            'count_items.*.product_id' => 'المادة',
        ];
    }
}
