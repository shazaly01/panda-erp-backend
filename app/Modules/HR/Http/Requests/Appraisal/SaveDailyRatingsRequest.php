<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Appraisal;

use App\Modules\HR\Enums\AppraisalGrade;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveDailyRatingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date'                  => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'ratings'               => ['required', 'array', 'min:1', 'max:500'],
            'ratings.*.employee_id' => ['required', 'integer', 'distinct'],
            'ratings.*.grade'       => ['required', Rule::enum(AppraisalGrade::class)],
            'ratings.*.note'        => ['nullable', 'string', 'max:255', 'required_if:ratings.*.grade,' . AppraisalGrade::Weak->value],
        ];
    }

    public function messages(): array
    {
        return ['ratings.*.note.required_if' => 'اكتب سبب التقدير «ضعيف».'];
    }

    public function attributes(): array
    {
        return ['date' => 'اليوم', 'ratings' => 'التقييمات', 'ratings.*.grade' => 'التقدير', 'ratings.*.note' => 'السبب'];
    }
}
