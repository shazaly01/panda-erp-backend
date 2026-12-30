<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Leave;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveLeaveTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // LeaveTypePolicy
    }

    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('hr_leave_types', 'name')->ignore($this->route('leave_type'))->withoutTrashed(),
            ],
            'is_paid' => ['required', 'boolean'],
            // الإجازة بدون راتب لا رصيد لها
            'max_days_per_year' => [Rule::excludeIf(! $this->boolean('is_paid')), 'required', 'numeric', 'min:1', 'max:366'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.unique'                => 'يوجد نوع إجازة بهذا الاسم.',
            'max_days_per_year.required' => 'اكتب عدد الأيام في السنة.',
        ];
    }
}
