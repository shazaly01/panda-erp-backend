<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\Visit;

use App\Modules\Clinic\Enums\BookingSource;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreVisitRequest extends FormRequest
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
            'patient_id'        => ['required', 'integer', Rule::exists('clinic_patients', 'id')->whereNull('deleted_at')],
            'clinic_shift_id'   => ['nullable', 'integer', Rule::exists('clinic_shifts', 'id')->whereNull('deleted_at')],
            'visit_date'        => ['required', 'date', 'after_or_equal:today'],
            'booking_source'    => ['nullable', 'string', Rule::enum(BookingSource::class)],
            'chief_complaint'   => ['nullable', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'medical_center_id.required'                     => 'المركز الصحي مطلوب.',
            'medical_center_id.exists'                       => 'المركز الصحي المختار غير موجود.',
            'doctor_id.required'                             => 'الطبيب مطلوب.',
            'doctor_id.exists'                               => 'الطبيب المختار غير موجود.',
            'patient_id.required'                            => 'ملف المريض مطلوب.',
            'patient_id.exists'                              => 'ملف المريض المختار غير موجود.',
            'clinic_shift_id.exists'                         => 'الوردية المختارة غير موجودة.',
            'visit_date.required'                            => 'تاريخ الزيارة مطلوب.',
            'visit_date.date'                                => 'صيغة تاريخ الزيارة غير صحيحة.',
            'visit_date.after_or_equal'                      => 'تاريخ الزيارة لا يمكن أن يكون في الماضي.',
            'booking_source.Illuminate\Validation\Rules\Enum' => 'مصدر الحجز غير صالح.',
        ];
    }
}