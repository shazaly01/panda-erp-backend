<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Http\Requests;

use App\Modules\Kitchen\Enums\MovementType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreSectionMovementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type'            => ['required', Rule::in(MovementType::manualValues())],
            'product_id'      => ['required', 'integer', Rule::exists('inventory_products', 'id')->withoutTrashed()],
            'product_unit_id' => ['nullable', 'integer', Rule::exists('inventory_product_units', 'id')->withoutTrashed()],
            'quantity'        => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'warehouse_id'    => ['nullable', 'required_if:type,' . MovementType::Return->value, 'integer', Rule::exists('inventory_warehouses', 'id')->withoutTrashed()],
            'notes'           => ['nullable', 'string', 'max:500'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            SaveKitchenSectionRequest::assertUnitsBelong($v, 'items', [$this->only(['product_id', 'product_unit_id'])]);
        });
    }

    public function attributes(): array
    {
        return ['type' => 'النوع', 'product_id' => 'الصنف', 'quantity' => 'الكمية', 'warehouse_id' => 'المخزن'];
    }

    public function messages(): array
    {
        return ['warehouse_id.required_if' => 'اختر المخزن الذي عادت إليه المادة.'];
    }
}
