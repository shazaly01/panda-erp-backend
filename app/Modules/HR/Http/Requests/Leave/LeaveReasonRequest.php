<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Leave;

use Illuminate\Foundation\Http\FormRequest;

/**
 * الرفض والإلغاء: السبب مطلوب لأن الموظف يراه
 */
class LeaveReasonRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // LeaveRequestPolicy@approve في المتحكم
    }

    public function rules(): array
    {
        return [
            'reason'          => ['required', 'string', 'max:300'],
            'confirm_payroll' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return ['reason.required' => 'اكتب السبب، فالموظف يراه في طلبه.'];
    }
}
