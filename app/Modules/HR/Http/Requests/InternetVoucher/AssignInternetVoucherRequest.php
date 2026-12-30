<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\InternetVoucher;

use App\Modules\HR\Models\InternetVoucher;
use Illuminate\Foundation\Http\FormRequest;

class AssignInternetVoucherRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('assign', InternetVoucher::class);
    }

    public function rules(): array
    {
        return [
            // التحقق من أن رقم الموظف موجود في قاعدة البيانات
            'employee_id' => ['required', 'numeric', 'exists:employees,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'employee_id.required' => 'يرجى تحديد الموظف المراد صرف الكود له.',
            'employee_id.numeric'  => 'معرف الموظف غير صالح.',
            'employee_id.exists'   => 'هذا الموظف غير مسجل في النظام.',
        ];
    }
}
