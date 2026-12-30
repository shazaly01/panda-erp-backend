<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Contract;

use App\Modules\HR\Models\Employee;
use App\Modules\HR\Support\PayPeriodCalendar;
use Carbon\Carbon;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class StoreContractRequest extends FormRequest
{
    /**
     * تحديد ما إذا كان المستخدم مخولاً لإجراء هذا الطلب.
     * يتم التفويض الفعلي مركزيًا عبر الـ Policy الخاصة بالعقود.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * قواعد التحقق المطبقة على الطلب.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'employee_id'         => ['required', 'exists:employees,id'],
            'salary_structure_id' => ['required', 'exists:salary_structures,id'],
            'overtime_policy_id'  => ['nullable', 'exists:hr_overtime_policies,id'],
            'pay_group_id'        => ['required', 'exists:hr_pay_groups,id'],

            // ربط العقد إلزامياً بقالب جدولة عمل (Working Schedule)
            'working_schedule_id' => ['required', 'exists:hr_working_schedules,id'],

            // استقبال وفحص نمط تسجيل الحضور (يدوي أم تلقائي) لمنع إجبار الموديل له على الوضع اليدوي
            'attendance_mode'     => ['required', 'string', 'in:manual,auto'],

            'basic_salary'        => ['required', 'numeric', 'min:0'],
            'start_date'          => ['required', 'date'],
            'end_date'            => ['nullable', 'date', 'after:start_date'],
            'attachment'          => ['nullable', 'file', 'mimes:pdf,jpg,png', 'max:2048'],

            // البنود المتكررة المخصصة على مستوى العقد (مثل الجمعية أو صندوق دعم العاملين أو بدل خاص)
            'custom_salary_rules'                  => ['nullable', 'array'],
            'custom_salary_rules.*.salary_rule_id' => ['required', 'integer', 'exists:salary_rules,id'],
            'custom_salary_rules.*.value'          => ['required', 'numeric', 'min:0'],
            'custom_salary_rules.*.start_date'     => ['nullable', 'date'],
            'custom_salary_rules.*.end_date'       => ['nullable', 'date', 'after_or_equal:custom_salary_rules.*.start_date'],
            'custom_salary_rules.*.is_active'      => ['boolean'],
            'custom_salary_rules.*.notes'          => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $employee = Employee::query()->find($this->integer('employee_id'));

                if ($employee?->status?->hasLeft()) {
                    $validator->errors()->add('employee_id', 'الموظف خارج الخدمة. أعده للخدمة أولاً من زر «إجراء وظيفي» في ملفه.');

                    return;
                }

                $this->checkPeriodStart($validator, $employee);
            },
        ];
    }

    /**
     * راتب الفترة يُحسب بعقد واحد: إذا عمل الموظف أول الفترة بعقد سابق فالعقد الجديد من وسطها يُضيع تلك الأيام
     */
    private function checkPeriodStart(Validator $validator, ?Employee $employee): void
    {
        $startDate = Carbon::parse($this->input('start_date'))->toDateString();
        $period = (new PayPeriodCalendar($this->integer('pay_group_id')))->periodContaining($startDate);

        if ($employee === null || $period === null || $period->start_date->toDateString() === $startDate) {
            return;
        }

        $previous = $employee->contractForPeriod($period);

        if ($previous !== null && $previous->start_date->toDateString() < $startDate) {
            $nextStart = $period->end_date->copy()->addDay()->toDateString();

            $validator->errors()->add(
                'start_date',
                "للموظف عقد سابق في هذه الفترة، وراتبها يُحسب بعقد واحد. ابدأ العقد من {$period->start_date->toDateString()} أو {$nextStart}."
            );
        }
    }
}
