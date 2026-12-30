<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Custody;

use App\Modules\HR\Enums\CustodyCondition;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateCustodyFromIssueRequest extends FormRequest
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
            'purchase_issue_id' => ['required', 'integer', 'exists:purchasing_issues,id'],
            // بدون موظف تدخل الكمية مخزن العهد وتُوزَّع لاحقاً
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'category_id' => ['nullable', 'integer', 'exists:hr_custody_categories,id'],
            'received_date' => ['nullable', 'date'],
            'condition' => ['nullable', 'string', Rule::in(CustodyCondition::values())],
            'item_ids' => ['nullable', 'array'],
            'item_ids.*' => ['integer', 'exists:purchasing_issue_items,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
