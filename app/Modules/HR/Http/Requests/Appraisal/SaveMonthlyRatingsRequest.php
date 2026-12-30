<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Appraisal;

use App\Modules\HR\Enums\AppraisalGrade;
use App\Modules\HR\Models\AppraisalPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveMonthlyRatingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'month'                      => ['required', 'date_format:Y-m', 'before_or_equal:' . now()->format('Y-m')],
            'ratings'                    => ['required', 'array', 'min:1', 'max:500'],
            'ratings.*.employee_id'      => ['required', 'integer', 'distinct'],
            'ratings.*.supervisor_grade' => ['nullable', Rule::enum(AppraisalGrade::class), 'required_without:ratings.*.manager_grades'],
            'ratings.*.supervisor_note'  => ['nullable', 'string', 'max:255'],
            // كل النقاط معاً، فلا يُحسب تقييم ناقص
            'ratings.*.manager_grades'   => ['nullable', 'array', 'list', 'size:' . count(AppraisalPolicy::current()->manager_points)],
            'ratings.*.manager_grades.*' => ['required', Rule::enum(AppraisalGrade::class)],
            'ratings.*.manager_note'     => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $weak = AppraisalGrade::Weak->value;
            foreach ($this->input('ratings') as $index => $rating) {
                if (($rating['supervisor_grade'] ?? null) === $weak && blank($rating['supervisor_note'] ?? null)) {
                    $validator->errors()->add("ratings.{$index}.supervisor_note", 'اكتب سبب التقدير «ضعيف».');
                }
                if (in_array($weak, $rating['manager_grades'] ?? [], true) && blank($rating['manager_note'] ?? null)) {
                    $validator->errors()->add("ratings.{$index}.manager_note", 'اكتب سبب التقدير «ضعيف».');
                }
            }
        });
    }

    public function messages(): array
    {
        return ['ratings.*.manager_grades.size' => 'قيّم كل النقاط.'];
    }

    public function attributes(): array
    {
        return ['month' => 'الشهر', 'ratings' => 'التقييمات', 'ratings.*.supervisor_grade' => 'التقدير', 'ratings.*.manager_grades.*' => 'التقدير'];
    }
}
