<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\MedicalRecord;

use App\Modules\Clinic\Enums\VerificationStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VerifyMedicalRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'verification_status' => ['required', 'string', Rule::in([VerificationStatus::APPROVED->value, VerificationStatus::REJECTED->value])],
            'quick_notes'         => ['nullable', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'verification_status.required' => 'حالة الاعتماد مطلوبة.',
            'verification_status.in'       => 'حالة الاعتماد يجب أن تكون معتمد أو مرفوض.',
        ];
    }
}