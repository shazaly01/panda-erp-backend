<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Custody;

use App\Modules\HR\Enums\CustodyCondition;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TransferCustodyRequest extends FormRequest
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
            'to_employee_id' => ['required', 'integer', 'exists:employees,id'],
            'holding_id' => ['nullable', 'integer'],
            'quantity' => ['nullable', 'integer', 'min:1'],
            'action_date' => ['nullable', 'date'],
            'condition' => ['nullable', 'string', Rule::in(CustodyCondition::values())],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
