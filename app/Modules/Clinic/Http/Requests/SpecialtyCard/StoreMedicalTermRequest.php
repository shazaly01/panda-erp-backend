<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\SpecialtyCard;

use App\Modules\Clinic\Enums\MedicalTermCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMedicalTermRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'category'           => ['required', 'string', Rule::enum(MedicalTermCategory::class)],
            'specialty_id'       => ['required_if:category,complaint,diagnosis', 'nullable', 'integer', Rule::exists('clinic_specialties', 'id')->whereNull('deleted_at')],
            'specialty_field_id' => ['required_if:category,field', 'prohibited_unless:category,field', 'nullable', 'integer', Rule::exists('clinic_specialty_fields', 'id')->whereNull('deleted_at')->where('type', 'choice')],
            // الفاصلة تفصل بين الخيارات في الزيارة، فلا تكون داخل الاسم
            'name'               => ['required', 'string', 'max:150', 'not_regex:/[،,\n]/u'],
            'keywords'           => ['nullable', 'string', 'max:255'],
            'has_side'           => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'specialty_id.required_if'       => 'التخصص مطلوب.',
            'specialty_field_id.required_if' => 'السؤال مطلوب.',
            'specialty_field_id.exists'      => 'هذا السؤال محذوف أو ليست له قائمة.',
            'name.required'                  => 'اكتب الخيار.',
            'name.max'                       => 'الخيار يجب ألا يتجاوز 150 حرفاً.',
            'name.not_regex'                 => 'اكتب خياراً واحداً دون فاصلة.',
        ];
    }
}
