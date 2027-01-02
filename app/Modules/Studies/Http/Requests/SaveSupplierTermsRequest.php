<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Requests;

use App\Modules\Studies\Enums\CommissionType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveSupplierTermsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'supplier_id'          => ['required', 'integer', Rule::exists('partners', 'id')->where('is_supplier', true)->withoutTrashed()],
            'commission_type'      => ['required', Rule::enum(CommissionType::class)],
            'commission_value'     => ['required', 'decimal:0,2', 'gt:0', Rule::when($this->input('commission_type') === CommissionType::Percent->value, 'max:100', 'max:999999999999')],
            'covers_repeat_orders' => ['sometimes', 'boolean'],
            'notes'                => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'supplier_id.required'      => 'اختر المورد.',
            'supplier_id.exists'        => 'المورد غير موجود.',
            'commission_value.required' => 'اكتب العمولة.',
        ];
    }
}
