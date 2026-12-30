<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EligiblePayrollEmployeeResource extends JsonResource
{
    /**
     * تحويل الكائن إلى مصفوفة JSON
     */
    public function toArray(Request $request): array
    {
        // عقد الفترة نفسها: قد يختلف عن العقد الحالي بعد ترقية أو خروج
        $contract = $this->periodContract ?? $this->activeContract ?? $this->currentContract;

        return [
            'id'              => $this->id,
            'full_name'       => $this->full_name,
            'employee_number' => $this->employee_number,
            'status'          => $this->resolveStatus(),
            'payment_method'  => $this->payment_method instanceof \BackedEnum ? $this->payment_method->value : ($this->payment_method ?? 'bank'),
            'basic_salary'    => $contract ? (float) $contract->basic_salary : 0.0,

            'department'      => $this->whenLoaded('department', function () {
                return [
                    'id'   => $this->department->id,
                    'name' => $this->department->name,
                ];
            }),

            'position'        => $this->whenLoaded('position', function () {
                return [
                    'id'   => $this->position->id,
                    'name' => $this->position->name,
                ];
            }),

            // حالة الترحيل المحسوبة مسبقاً للفترة المالية المحددة
            'is_processed'    => (bool) ($this->is_processed ?? false),
        ];
    }

    /**
     * استخراج قيمة الحالة بأمان
     */
    protected function resolveStatus(): mixed
    {
        if ($this->status instanceof \BackedEnum) {
            return $this->status->value;
        }

        return $this->status;
    }
}
