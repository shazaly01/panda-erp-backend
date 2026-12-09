<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\DoctorSchedule;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDoctorScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'medical_center_id' => ['required', 'integer', Rule::exists('clinic_centers', 'id')->whereNull('deleted_at')],
            'doctor_id'         => ['required', 'integer', Rule::exists('clinic_doctors', 'id')->whereNull('deleted_at')],
            'day_of_week'       => ['required', 'integer', 'between:0,6'],
            'shift_label'       => ['nullable', 'string', 'max:50'],
            'start_time'        => ['required', 'date_format:H:i'],
            'end_time'          => ['required', 'date_format:H:i', 'after:start_time'],
            'max_bookings'      => ['nullable', 'integer', 'min:1', 'max:500'],
            'is_active'         => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'medical_center_id.required' => 'المركز الصحي مطلوب.',
            'medical_center_id.exists'   => 'المركز الصحي المختار غير موجود.',
            'doctor_id.required'         => 'الطبيب مطلوب.',
            'doctor_id.exists'           => 'الطبيب المختار غير موجود.',
            'day_of_week.required'       => 'يوم الأسبوع مطلوب.',
            'day_of_week.between'        => 'يوم الأسبوع يجب أن يكون رقماً بين 0 (الأحد) و 6 (السبت).',
            'start_time.required'        => 'وقت بداية الدوام مطلوب.',
            'start_time.date_format'     => 'صيغة وقت البداية يجب أن تكون HH:MM.',
            'end_time.required'          => 'وقت نهاية الدوام مطلوب.',
            'end_time.date_format'       => 'صيغة وقت النهاية يجب أن تكون HH:MM.',
            'end_time.after'             => 'وقت النهاية يجب أن يكون بعد وقت البداية.',
        ];
    }
}