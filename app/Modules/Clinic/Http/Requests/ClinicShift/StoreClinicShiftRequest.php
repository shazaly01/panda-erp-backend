<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\ClinicShift;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreClinicShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'medical_center_id'    => ['required', 'integer', Rule::exists('clinic_centers', 'id')->whereNull('deleted_at')],
            'doctor_id'            => ['required', 'integer', Rule::exists('clinic_doctors', 'id')->whereNull('deleted_at')],
            'schedule_id'          => ['nullable', 'integer', Rule::exists('clinic_doctor_schedules', 'id')->whereNull('deleted_at')],
            'shift_date'           => ['required', 'date'],
            'shift_label'          => ['nullable', 'string', 'max:50'],
            'scheduled_start_time' => ['nullable', 'date_format:H:i'],
            'scheduled_end_time'   => ['nullable', 'date_format:H:i', Rule::when($this->filled('scheduled_start_time'), ['after:scheduled_start_time'])],
            'notes'                => ['nullable', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'medical_center_id.required'       => 'المركز الصحي مطلوب.',
            'medical_center_id.exists'         => 'المركز الصحي المختار غير موجود.',
            'doctor_id.required'               => 'الطبيب مطلوب.',
            'doctor_id.exists'                 => 'الطبيب المختار غير موجود.',
            'schedule_id.exists'               => 'جدول الدوام المرتبط غير موجود.',
            'shift_date.required'              => 'تاريخ الوردية مطلوب.',
            'shift_date.date'                  => 'صيغة تاريخ الوردية غير صحيحة.',
            'scheduled_start_time.date_format' => 'صيغة وقت البداية المجدول يجب أن تكون HH:MM.',
            'scheduled_end_time.date_format'   => 'صيغة وقت النهاية المجدول يجب أن تكون HH:MM.',
            'scheduled_end_time.after'         => 'وقت النهاية المجدول يجب أن يكون بعد وقت البداية.',
        ];
    }
}