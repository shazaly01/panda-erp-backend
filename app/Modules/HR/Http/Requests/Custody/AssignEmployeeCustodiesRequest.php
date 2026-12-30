<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Custody;

use Illuminate\Foundation\Http\FormRequest;

class AssignEmployeeCustodiesRequest extends FormRequest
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
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.custody_id' => ['required', 'integer', 'exists:hr_custodies,id'],
            'lines.*.holding_id' => ['nullable', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],
            'action_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
