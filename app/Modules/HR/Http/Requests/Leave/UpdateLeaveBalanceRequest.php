<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Leave;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateLeaveBalanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // LeaveTypePolicy@create في المتحكم
    }

    public function rules(): array
    {
        return [
            'employee_id'   => ['required', 'integer', Rule::exists('employees', 'id')->withoutTrashed()],
            'leave_type_id' => ['required', 'integer', Rule::exists('hr_leave_types', 'id')->where('is_paid', true)->withoutTrashed()],
            'year'          => ['required', 'integer', 'min:2000', 'max:2100'],
            'remaining'     => ['required', 'numeric', 'min:0', 'max:999'],
        ];
    }

    public function messages(): array
    {
        return [
            'remaining.required' => 'اكتب عدد الأيام المتبقية.',
            'remaining.min'      => 'الأيام المتبقية لا تقل عن صفر.',
        ];
    }
}
