<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\Patient;

use App\Modules\Clinic\Enums\PatientRelationType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApprovePatientLinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'relation_type' => ['required', 'string', Rule::enum(PatientRelationType::class)],
        ];
    }

    public function messages(): array
    {
        return [
            'relation_type.required' => 'يرجى تحديد صلة صاحب الملف بصاحب الحساب.',
            'relation_type.Illuminate\Validation\Rules\Enum' => 'صلة القرابة غير صالحة.',
        ];
    }
}
