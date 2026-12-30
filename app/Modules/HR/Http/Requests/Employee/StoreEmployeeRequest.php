<?php

namespace App\Modules\HR\Http\Requests\Employee;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use App\Modules\HR\Enums\Gender;
use App\Modules\HR\Enums\MaritalStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Enums\EmployeeStatus; // 🌟 تمت الإضافة
use App\Modules\HR\Enums\PaymentMethod;

class StoreEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        // نرجع true لترك المسؤولية للـ Policy المرتبط بالمتحكم
        return true;
    }

    public function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'max:200'],
            'national_id' => ['nullable', 'numeric', 'unique:employees,national_id'],
            'email' => ['nullable', 'email', 'unique:employees,email'],
            'phone' => ['nullable', 'string', 'max:20'],

            'employee_number' => ['nullable', 'string', 'unique:employees,employee_number'],
            'barcode' => ['nullable', 'string', 'unique:employees,barcode'],
            'join_date' => ['required', 'date'],

            'gender' => ['nullable', Rule::enum(Gender::class)],
            'marital_status' => ['nullable', Rule::enum(MaritalStatus::class)],
            'employment_type' => ['required', Rule::enum(EmploymentType::class)],
            'payment_method'  => ['nullable', Rule::enum(PaymentMethod::class)],

            // 🌟 تمت إضافة حقل الحالة لتجنب تجاهله من دالة validated() عند الإنشاء
            'status' => ['required', Rule::enum(EmployeeStatus::class)],

            'department_id' => ['nullable', 'exists:departments,id'],
            'position_id' => ['nullable', 'exists:positions,id'],
            'manager_id' => ['nullable', 'exists:employees,id'],
            'user_id' => [
                'nullable',
                'exists:users,id',
                Rule::unique('employees', 'user_id')->withoutTrashed(),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'user_id.unique' => 'حساب الدخول المختار مربوط بموظف آخر. لكل موظف حساب واحد.',
        ];
    }
}
