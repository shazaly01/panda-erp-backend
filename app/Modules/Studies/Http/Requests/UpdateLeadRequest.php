<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Requests;

use App\Modules\Studies\Enums\Fulfilment;
use App\Modules\Studies\Enums\LeadStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateLeadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status'            => ['sometimes', Rule::enum(LeadStatus::class)],
            'fulfilment'        => ['sometimes', Rule::enum(Fulfilment::class)],
            'supplier_id'       => ['nullable', 'integer', Rule::exists('partners', 'id')->where('is_supplier', true)->withoutTrashed()],
            'deal_amount'       => ['nullable', 'decimal:0,2', 'gt:0', 'max:999999999999'],
            'commission_amount' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999999999'],
            'staff_notes'       => ['nullable', 'string', 'max:3000'],
        ];
    }

    public function messages(): array
    {
        return ['supplier_id.exists' => 'المورد غير موجود.'];
    }
}
