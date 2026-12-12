<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class LoanResource extends JsonResource
{
    public function toArray($request): array
    {
        $installmentsLoaded = $this->relationLoaded('installments');
        $deductedInstallmentsCount = $installmentsLoaded
            ? $this->installments->where('status', 'deducted')->count()
            : null;
        $paidAmount = $installmentsLoaded
            ? round((float) $this->installments->where('status', 'deducted')->sum('amount'), 2)
            : null;
        $remainingAmount = $installmentsLoaded
            ? round(max(0.0, (float) $this->amount - (float) $paidAmount), 2)
            : null;

        return [
            'id'              => $this->id,
            'employee_id'     => $this->employee_id,
            'employee_name'   => $this->whenLoaded('employee', fn () => $this->employee?->full_name),
            'employee_number' => $this->whenLoaded('employee', fn () => $this->employee?->employee_number),

            'amount'         => (float) $this->amount,
            'reason'         => $this->reason,
            'voucher_id'     => $this->voucher_id,
            'voucher_number' => $this->whenLoaded('voucher', fn () => $this->voucher?->number),

            'deduction_start_date' => $this->deduction_start_date?->format('Y-m-d'),
            'installments_count'   => (int) $this->installments_count,
            'estimated_installment' => (int) $this->installments_count > 0
                ? round((float) $this->amount / (int) $this->installments_count, 2)
                : (float) $this->amount,

            'status'           => $this->status,
            'approved_by_name' => $this->whenLoaded('approver', fn () => $this->approver?->full_name ?? $this->approver?->username),

            'deducted_installments_count' => $deductedInstallmentsCount,
            'paid_amount'                 => $paidAmount,
            'remaining_amount'            => $remainingAmount,

            'installments' => $this->whenLoaded('installments', function () {
                return $this->installments->map(fn ($inst): array => [
                    'id'                   => $inst->id,
                    'loan_id'              => $inst->loan_id,
                    'amount'               => round((float) $inst->amount, 2),
                    'due_month'            => $inst->due_month?->format('Y-m-d'),
                    'status'               => $inst->status,
                    'payroll_batch_id'     => $inst->payroll_batch_id,
                    'payroll_batch_number' => $inst->relationLoaded('payrollBatch') ? $inst->payrollBatch?->number : null,
                ])->values()->all();
            }),

            'requested_at' => $this->created_at?->format('Y-m-d H:i:s'),
        ];
    }
}
