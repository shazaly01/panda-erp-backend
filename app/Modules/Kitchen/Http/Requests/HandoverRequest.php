<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * التسليم والاستلام، وتصحيح جرد آخر وردية (counts وحدها)
 */
class HandoverRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'cook_id'                  => ['nullable', 'integer', Rule::exists('kit_cooks', 'id')->withoutTrashed()],
            'notes'                    => ['nullable', 'string', 'max:1000'],
            'counts'                   => [$this->isMethod('put') ? 'required' : 'sometimes', 'array'],
            'counts.*.product_id'      => ['required', 'integer', 'distinct', Rule::exists('inventory_products', 'id')],
            'counts.*.product_unit_id' => ['nullable', 'integer', Rule::exists('inventory_product_units', 'id')],
            'counts.*.quantity'        => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(fn (Validator $v) => SaveKitchenSectionRequest::assertUnitsBelong($v, 'counts', $this->input('counts')));
    }

    public function attributes(): array
    {
        return ['cook_id' => 'الطباخ', 'counts' => 'الجرد', 'counts.*.quantity' => 'الكمية الباقية', 'counts.*.product_id' => 'المادة'];
    }
}
