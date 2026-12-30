<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Custody;

use App\Modules\HR\Enums\CustodyCondition;
use App\Modules\HR\Enums\CustodyStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReturnCustodyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'holding_id' => ['nullable', 'integer'],
            'quantity' => ['nullable', 'integer', 'min:1'],
            'action_date' => ['nullable', 'date'],
            'condition' => ['nullable', 'string', Rule::in(CustodyCondition::values())],
            'return_to_warehouse' => ['sometimes', 'boolean'],
            'warehouse_id' => ['nullable', 'integer', 'exists:inventory_warehouses,id'],
            'target_status' => [
                'nullable',
                'string',
                Rule::in([
                    CustodyStatus::Available->value,
                    CustodyStatus::InMaintenance->value,
                    CustodyStatus::Damaged->value,
                ]),
            ],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
