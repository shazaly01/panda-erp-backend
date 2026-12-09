<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\Visit;

use Illuminate\Foundation\Http\FormRequest;

class UpdateVisitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'chief_complaint'  => ['nullable', 'string'],
            'diagnosis'        => ['nullable', 'string'],
            'doctor_notes'     => ['nullable', 'string'],
            'follow_up_date'   => ['nullable', 'date', 'after_or_equal:today'],
            'cancelled_reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'follow_up_date.date'           => 'صيغة تاريخ المراجعة غير صحيحة.',
            'follow_up_date.after_or_equal' => 'تاريخ المراجعة لا يمكن أن يكون في الماضي.',
            'cancelled_reason.max'          => 'سبب الإلغاء يجب ألا يتجاوز 255 حرفاً.',
        ];
    }
}