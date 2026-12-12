<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Payroll;

use App\Modules\HR\Policies\PayrollPolicy;
use Illuminate\Foundation\Http\FormRequest;

class DisbursePayrollBatchRequest extends FormRequest
{
    /**
     * التحقق من صلاحية المستخدم لتنفيذ صرف مسير الرواتب المعتمد
     */
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('postBatch', PayrollPolicy::class);
    }

    /**
     * قواعد التحقق الخاصة بتسجيل الصرف المحاسبي المباشر من داخل المسير
     */
    public function rules(): array
    {
        return [
            'bank_account_id'   => ['nullable', 'integer', 'exists:bank_accounts,id', 'required_without:box_id'],
            'box_id'            => ['nullable', 'integer', 'exists:boxes,id', 'required_without:bank_account_id'],
            'disbursement_date' => ['nullable', 'date'],
        ];
    }

    public function messages(): array
    {
        return [
            'bank_account_id.required_without' => 'يجب اختيار حساب بنكي أو خزينة واحدة على الأقل لتسجيل الصرف.',
            'box_id.required_without'          => 'يجب اختيار خزينة أو حساب بنكي واحد على الأقل لتسجيل الصرف.',
            'bank_account_id.exists'           => 'الحساب البنكي المحدد غير موجود في النظام.',
            'box_id.exists'                    => 'الخزينة المحددة غير موجودة في النظام.',
            'disbursement_date.date'           => 'تاريخ الصرف غير صالح.',
        ];
    }
}
