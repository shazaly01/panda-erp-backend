<?php

namespace App\Modules\HR\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ContractResource extends JsonResource
{
    /**
     * تحويل كائن العقد إلى مصفوفة JSON آمنة ومعزولة هندسياً.
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,

            'employee' => $this->whenLoaded('employee', function() {
                return $this->employee ? [
                    'id' => $this->employee->id,
                    'full_name' => $this->employee->full_name,
                    'employee_number' => $this->employee->employee_number,
                ] : null;
            }),

            'basic_salary' => $this->basic_salary,

            'salary_structure' => $this->whenLoaded('salaryStructure', function() {
                return $this->salaryStructure ? [
                    'id' => $this->salaryStructure->id,
                    'name' => $this->salaryStructure->name
                ] : null;
            }),

            'overtime_policy' => $this->whenLoaded('overtimePolicy', function() {
                return $this->overtimePolicy ? new OvertimePolicyResource($this->overtimePolicy) : null;
            }),

            'pay_group_id' => $this->pay_group_id,
            'pay_group' => $this->whenLoaded('payGroup', function() {
                return $this->payGroup ? [
                    'id' => $this->payGroup->id,
                    'name' => $this->payGroup->name,
                    'frequency' => $this->payGroup->frequency?->value ?? $this->payGroup->frequency,
                ] : null;
            }),

            'working_schedule_id' => $this->working_schedule_id,
            'working_schedule' => $this->whenLoaded('workingSchedule', function() {
                return $this->workingSchedule ? [
                    'id' => $this->workingSchedule->id,
                    'name' => $this->workingSchedule->name,
                ] : null;
            }),

            'start_date' => $this->start_date?->format('Y-m-d'),
            'end_date' => $this->end_date?->format('Y-m-d'),
            'is_active' => $this->is_active,
            'attachment_url' => $this->attachment_path ? url('storage/'.$this->attachment_path) : null,

            'custom_salary_rules' => $this->whenLoaded('customSalaryRules', function () {
                return $this->customSalaryRules->map(fn ($item): array => [
                    'id'             => $item->id,
                    'salary_rule_id' => $item->salary_rule_id,
                    'rule_code'      => $item->salaryRule?->code,
                    'rule_name'      => $item->salaryRule?->name,
                    'category'       => $item->salaryRule?->category?->value,
                    'deduction_stage'=> $item->salaryRule?->deduction_stage?->value ?? 'pre_net',
                    'value'          => (float) $item->value,
                    'start_date'     => $item->start_date?->format('Y-m-d'),
                    'end_date'       => $item->end_date?->format('Y-m-d'),
                    'is_active'      => (bool) $item->is_active,
                    'notes'          => $item->notes,
                ])->values()->all();
            }),
        ];
    }
}
