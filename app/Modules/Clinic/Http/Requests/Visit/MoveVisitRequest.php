<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\Visit;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MoveVisitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $lastDay = today()->addDays((int) config('clinic.staff_booking_days_ahead'))->toDateString();

        return [
            'doctor_id'   => ['required', 'integer', Rule::exists('clinic_doctors', 'id')->whereNull('deleted_at')],
            'schedule_id' => ['required', 'integer'],
            'visit_date'  => ['required', 'date_format:Y-m-d', 'after_or_equal:today', "before_or_equal:{$lastDay}"],
        ];
    }

    public function messages(): array
    {
        return [
            'doctor_id.required'         => 'الطبيب مطلوب.',
            'doctor_id.exists'           => 'الطبيب المختار غير موجود.',
            'schedule_id.required'       => 'يرجى اختيار فترة الدوام لهذا اليوم.',
            'visit_date.required'        => 'تاريخ الموعد الجديد مطلوب.',
            'visit_date.date_format'     => 'صيغة تاريخ الموعد غير صحيحة.',
            'visit_date.after_or_equal'  => 'لا يمكن نقل الموعد إلى يوم مضى.',
            'visit_date.before_or_equal' => 'هذا التاريخ أبعد من المدى المسموح للحجز.',
        ];
    }
}
