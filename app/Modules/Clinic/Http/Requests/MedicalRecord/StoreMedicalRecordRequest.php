<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\MedicalRecord;

use App\Modules\Clinic\Enums\MedicalRecordCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMedicalRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'patient_id'        => ['required', 'integer', Rule::exists('clinic_patients', 'id')->whereNull('deleted_at')],
            'visit_id'          => ['nullable', 'integer', Rule::exists('clinic_visits', 'id')->whereNull('deleted_at')],
            'medical_center_id' => ['nullable', 'integer', Rule::exists('clinic_centers', 'id')->whereNull('deleted_at')],
            'doctor_id'         => ['nullable', 'integer', Rule::exists('clinic_doctors', 'id')->whereNull('deleted_at')],
            'category'          => ['required', 'string', Rule::enum(MedicalRecordCategory::class)],
            'title'             => ['nullable', 'string', 'max:150'],
            'record_date'       => ['required', 'date', 'before_or_equal:today'],
            'file'              => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'quick_notes'       => ['nullable', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'patient_id.required'                       => 'ملف المريض مطلوب.',
            'patient_id.exists'                         => 'ملف المريض المختار غير موجود.',
            'visit_id.exists'                           => 'الزيارة المرتبطة غير موجودة.',
            'medical_center_id.exists'                  => 'المركز الصحي المختار غير موجود.',
            'doctor_id.exists'                          => 'الطبيب المختار غير موجود.',
            'category.required'                         => 'تصنيف المستند الطبي مطلوب.',
            'category.Illuminate\Validation\Rules\Enum' => 'تصنيف المستند الطبي غير صالح.',
            'title.max'                                 => 'عنوان المستند يجب ألا يتجاوز 150 حرفاً.',
            'record_date.required'                      => 'تاريخ التقرير أو الفحص مطلوب.',
            'record_date.date'                          => 'صيغة تاريخ التقرير غير صحيحة.',
            'record_date.before_or_equal'               => 'تاريخ التقرير لا يمكن أن يكون في المستقبل.',
            'file.required'                             => 'إرفاق الملف الطبي مطلوب.',
            'file.file'                                 => 'المرفق يجب أن يكون ملفاً صالحاً.',
            'file.mimes'                                => 'صيغة الملف غير مدعومة (المسموح: JPG, PNG, WebP, PDF).',
            'file.max'                                  => 'حجم الملف يجب ألا يتجاوز 10 ميجابايت.',
        ];
    }
}