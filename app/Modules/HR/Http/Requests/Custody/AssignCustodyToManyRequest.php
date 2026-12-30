<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Custody;

use Illuminate\Foundation\Http\FormRequest;

class AssignCustodyToManyRequest extends FormRequest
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
            'lines.*.employee_id' => ['required', 'integer', 'distinct', 'exists:employees,id'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],
            'holding_id' => ['nullable', 'integer'],
            'action_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.*.employee_id.required' => 'اختر الموظف في كل سطر.',
            'lines.*.employee_id.distinct' => 'نفس الموظف مكرر في أكثر من سطر.',
            'lines.*.quantity.required' => 'اكتب الكمية لكل موظف.',
            'lines.*.quantity.min' => 'الكمية لكل موظف واحد على الأقل.',
        ];
    }
}
