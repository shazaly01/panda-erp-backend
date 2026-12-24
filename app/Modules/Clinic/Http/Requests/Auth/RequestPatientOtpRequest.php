<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\Auth;

use App\Modules\Clinic\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;

class RequestPatientOtpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('phone')) && trim($this->input('phone')) !== '') {
            $this->merge(['phone' => PhoneNumber::normalize($this->input('phone'))]);
        }
    }

    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'regex:/^[1-9]\d{8,14}$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.required' => 'رقم الهاتف مطلوب.',
            'phone.regex'    => 'رقم الهاتف غير صحيح.',
        ];
    }
}
