<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\ClinicShift;

use Illuminate\Foundation\Http\FormRequest;

class NextPatientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // يجب إرساله دائماً، و null تعني أن الموظف يرى الغرفة فارغة
            'current_visit_id' => ['present', 'nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'current_visit_id.present' => 'يجب تحديد المريض الموجود في الغرفة حالياً.',
            'current_visit_id.integer' => 'رقم الزيارة الحالية غير صحيح.',
        ];
    }

    public function currentVisitId(): ?int
    {
        $id = $this->validated('current_visit_id');

        return $id !== null ? (int) $id : null;
    }
}
