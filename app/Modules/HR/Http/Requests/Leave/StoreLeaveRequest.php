<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Leave;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLeaveRequest extends FormRequest
{
    /**
     * تحديد الصلاحية (تمت معالجتها بالفعل في طبقة الـ Policies)
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * قواعد التحقق
     */
    public function rules(): array
    {
        return [
            // يرسله من يدير الإجازات عند الإدخال نيابة عن موظف، وبدونه الطلب لصاحب الحساب
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],

            // التحقق من أن نوع الإجازة صحيح وموجود
            'leave_type_id' => ['required', 'integer', Rule::exists('hr_leave_types', 'id')->withoutTrashed()],

            // تواريخ الإجازة
            'start_date' => ['required', 'date'],

            // يجب أن يكون تاريخ النهاية مساوياً لتاريخ البداية (إجازة يوم واحد) أو بعده
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],

            // السبب اختياري، ولكن نضع له حداً أقصى لتجنب إدخال نصوص ضخمة
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * رسائل الخطأ المخصصة (اختياري لتوضيح الخطأ للمستخدم)
     */
    public function messages(): array
    {
        return [
            'end_date.after_or_equal' => 'تاريخ نهاية الإجازة يجب أن يكون مساوياً أو بعد تاريخ البداية.',
        ];
    }
}
