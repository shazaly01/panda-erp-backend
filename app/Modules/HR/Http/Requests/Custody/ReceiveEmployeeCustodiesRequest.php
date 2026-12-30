<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Custody;

use App\Modules\HR\Enums\CustodyCondition;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReceiveEmployeeCustodiesRequest extends FormRequest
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
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.holding_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],
            'lines.*.outcome' => ['required', 'string', Rule::in([
                'available',
                'in_maintenance',
                'damaged',
                'lost',
                'consumed',
                'returned_to_warehouse',
            ])],
            'lines.*.condition' => ['nullable', 'string', Rule::in(CustodyCondition::values())],
            'action_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
