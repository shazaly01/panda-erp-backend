<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\Visit;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePatientVisitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $lastDay = today()->addDays((int) config('clinic.patient_app.booking_days_ahead'))->toDateString();

        return [
            'medical_center_id' => ['required', 'integer', Rule::exists('clinic_centers', 'id')->whereNull('deleted_at')],
            'doctor_id'         => ['required', 'integer', Rule::exists('clinic_doctors', 'id')->whereNull('deleted_at')],
            'patient_id'        => ['required', 'integer', Rule::exists('clinic_patients', 'id')->whereNull('deleted_at')->where('patient_account_id', $this->user()?->id)],
            'schedule_id'       => ['required', 'integer'],
            'visit_date'        => ['required', 'date_format:Y-m-d', 'after_or_equal:today', "before_or_equal:{$lastDay}"],
            'chief_complaint'   => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'medical_center_id.required' => 'المركز الصحي مطلوب.',
            'medical_center_id.exists'   => 'المركز الصحي المختار غير موجود.',
            'doctor_id.required'         => 'الطبيب مطلوب.',
            'doctor_id.exists'           => 'الطبيب المختار غير موجود.',
            'patient_id.required'        => 'ملف المريض مطلوب.',
            'patient_id.exists'          => 'ملف المريض المحدد لا يتبع لحسابك.',
            'schedule_id.required'       => 'يرجى اختيار فترة الحجز.',
            'visit_date.required'        => 'تاريخ الزيارة مطلوب.',
            'visit_date.date_format'     => 'صيغة تاريخ الزيارة غير صحيحة.',
            'visit_date.after_or_equal'  => 'تاريخ الزيارة لا يمكن أن يكون في الماضي.',
            'visit_date.before_or_equal' => 'الحجز غير متاح لهذا التاريخ بعد.',
            'chief_complaint.max'        => 'وصف الشكوى يجب ألا يتجاوز 1000 حرف.',
        ];
    }
}
