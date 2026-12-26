<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Requests;

use App\Modules\Projects\Enums\FundingType;
use App\Modules\Projects\Enums\ProjectStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'                        => ['sometimes', 'required', 'string', 'max:150'],
            'status'                      => ['sometimes', Rule::enum(ProjectStatus::class)],
            'funding_type'                => ['sometimes', Rule::enum(FundingType::class)],
            'supervisors_percent'         => ['sometimes', 'required', 'decimal:0,2', 'min:0', 'max:100'],
            'opening_loss'                => ['sometimes', 'required', 'decimal:0,2', 'min:0'],
            'start_date'                  => ['nullable', 'date_format:Y-m-d'],
            'end_date'                    => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'notes'                       => ['nullable', 'string', 'max:2000'],
            'supervisors'                 => ['sometimes', 'array', 'max:50'],
            'supervisors.*.party_type'    => ['required', Rule::in(['member', 'employee', 'partner'])],
            'supervisors.*.party_id'      => ['required', 'integer'],
            'supervisors.*.share_percent' => ['required', 'decimal:0,2', 'gt:0', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'                        => 'اسم المشروع مطلوب.',
            'end_date.after_or_equal'              => 'تاريخ النهاية قبل تاريخ البداية.',
            'supervisors.*.party_id.required'      => 'اختر المشرف.',
            'supervisors.*.share_percent.required' => 'حصة المشرف مطلوبة.',
        ];
    }
}
