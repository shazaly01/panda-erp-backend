<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RejectMembershipRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decision_ref'   => ['nullable', 'string', 'max:100'],
            'decision_date'  => ['nullable', 'date_format:Y-m-d'],
            'decision_notes' => ['required', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'decision_notes.required' => 'سبب الرفض مطلوب.',
        ];
    }
}
