<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class PayrollInputResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'employee_id'    => $this->employee_id,
            'employee_name'  => $this->whenLoaded('employee', fn() => $this->employee->full_name),
            'salary_rule_id' => $this->salary_rule_id,
            'salary_rule'    => $this->whenLoaded('salaryRule', function () {
                return $this->salaryRule ? [
                    'id'              => $this->salaryRule->id,
                    'code'            => $this->salaryRule->code,
                    'name'            => $this->salaryRule->name,
                    'category'        => $this->salaryRule->category?->value,
                    'deduction_stage' => $this->salaryRule->deduction_stage?->value ?? 'pre_net',
                ] : null;
            }),

            'type'   => $this->type,
            'amount' => (float) $this->amount, // ضمان إرجاع المبلغ كرقم عشري

            'date'   => $this->date->format('Y-m-d'),
            'reason' => $this->reason,

            // حالة المعالجة (مهمة جداً للواجهة الأمامية لإخفاء زر التعديل إذا كانت true)
            'is_processed' => (bool) $this->is_processed,

            // إظهار رقم مسير الرواتب فقط إذا تم الترحيل
            'payroll_batch_id' => $this->whenNotNull($this->payroll_batch_id),

            // بيانات ربط الجزاء التأديبي (لإظهار الشارة ومنع التعديل/الحذف المباشر في الواجهة)
            'disciplinary_action_id' => $this->disciplinary_action_id,
            'disciplinary_action' => $this->whenLoaded('disciplinaryAction', function () {
                return $this->disciplinaryAction ? [
                    'id'                => $this->disciplinaryAction->id,
                    'number'            => $this->disciplinaryAction->number,
                    'step_order'        => (int) $this->disciplinaryAction->step_order,
                    'action_type_label' => $this->disciplinaryAction->action_type_label,
                ] : null;
            }),

            'created_by_name' => $this->whenLoaded('creator', fn() => $this->creator->name),
        ];
    }
}