<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Custody;

use App\Modules\HR\Enums\CustodyCondition;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCustodyRequest extends FormRequest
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
            'code' => ['nullable', 'string', 'max:50', Rule::unique('hr_custodies', 'code')],
            'category_id' => ['nullable', 'integer', 'exists:hr_custody_categories,id'],
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'item_name' => ['required', 'string', 'max:150'],
            'brand' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'purchase_date' => ['nullable', 'date'],
            'received_date' => ['nullable', 'date'],
            'condition' => ['nullable', 'string', Rule::in(CustodyCondition::values())],
            'estimated_value' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'assign_notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
