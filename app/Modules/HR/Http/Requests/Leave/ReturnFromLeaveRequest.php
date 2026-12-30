<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Leave;

use Illuminate\Foundation\Http\FormRequest;

class ReturnFromLeaveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // LeaveRequestPolicy@approve في المتحكم
    }

    public function rules(): array
    {
        return [
            'last_day'        => ['required', 'date'],
            'confirm_payroll' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return ['last_day.required' => 'حدد آخر يوم أخذه الموظف من الإجازة.'];
    }
}
