<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Payroll;

use App\Modules\HR\Enums\DisbursementMode;
use App\Modules\HR\Policies\PayrollPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;

class PostPayrollBatchRequest extends FormRequest
{
    /**
     * التحقق من صلاحية المستخدم لاعتماد وترحيل أو تحديث مسير الرواتب
     */
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('postBatch', PayrollPolicy::class);
    }

    /**
     * قواعد التحقق الخاصة باعتماد أو تحديث المسير
     */
    public function rules(): array
    {
        return [
            'batch_id'                => ['nullable', 'integer', 'exists:payroll_batches,id'],
            'employee_ids'            => ['required', 'array', 'min:1'],
            'employee_ids.*'          => ['integer', 'exists:employees,id'],
            'pay_period_id'           => ['required', 'integer', 'exists:hr_pay_periods,id'],
            'run_type'                => ['required', 'string', 'in:regular,overtime_only'],
            'description'             => ['required', 'string', 'max:255'],
            'disbursed_amount'        => ['nullable', 'numeric', 'min:0'],
            'disbursement_percentage' => ['nullable', 'numeric', 'min:0'],
            'disbursement_mode'       => ['nullable', new Enum(DisbursementMode::class)],
            'bank_account_id'         => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'box_id'                  => ['nullable', 'integer', 'exists:boxes,id'],
        ];
    }

    /**
     * رسائل الخطأ باللغة العربية
     */
    public function messages(): array
    {
        return [
            'batch_id.integer'                => 'معرف المسير يجب أن يكون رقماً صحيحاً.',
            'batch_id.exists'                 => 'مسير الرواتب المحدد للتعديل غير موجود في النظام.',
            'employee_ids.required'           => 'يجب اختيار موظف واحد على الأقل لاعتماد وترحيل المسير.',
            'employee_ids.array'              => 'قائمة الموظفين المرسلة غير صالحة.',
            'employee_ids.min'                => 'يجب اختيار موظف واحد على الأقل.',
            'employee_ids.*.integer'          => 'معرف الموظف يجب أن يكون رقماً صحيحاً.',
            'employee_ids.*.exists'           => 'أحد الموظفين المحددين غير موجود في النظام.',
            'pay_period_id.required'          => 'يجب تحديد الفترة المالية المراد ترحيل رواتبها.',
            'pay_period_id.integer'           => 'معرف الفترة المالية يجب أن يكون رقماً صحيحاً.',
            'pay_period_id.exists'            => 'الفترة المالية المحددة غير موجودة في النظام.',
            'run_type.required'               => 'يجب تحديد نوع المسير (اعتيادي أو إضافي).',
            'run_type.in'                     => 'نوع المسير غير صالح. الخيارات المتاحة: regular أو overtime_only.',
            'description.required'            => 'وصف أو بيان مسير الرواتب مطلوب لإنشاء القيد المحاسبي.',
            'description.max'                 => 'وصف المسير يجب ألا يتجاوز 255 حرفاً.',
            'disbursed_amount.numeric'        => 'المبلغ المستلم للصرف يجب أن يكون قيمة رقمية صالحة.',
            'disbursed_amount.min'            => 'المبلغ المستلم للصرف لا يمكن أن يكون سالباً.',
            'disbursement_percentage.numeric' => 'نسبة الصرف المئوية يجب أن تكون رقماً صالحاً.',
            'disbursement_percentage.min'     => 'نسبة الصرف المئوية لا يمكن أن تقل عن 0%.',
            'bank_account_id.exists'          => 'الحساب البنكي المحدد للصرف غير موجود في النظام.',
            'box_id.exists'                   => 'الخزينة المحددة للصرف غير موجودة في النظام.',
        ];
    }
}