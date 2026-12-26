<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Requests;

use App\Modules\Projects\Enums\FundingType;
use App\Modules\Projects\Enums\ProjectStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // اسم لمشروع جديد يُنشأ مركز تكلفته معه، أو مركز تكلفة قائم
            'name'                        => ['required_without:cost_center_id', 'nullable', 'string', 'max:150'],
            'parent_cost_center_id'       => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->withoutTrashed()],
            'cost_center_id'              => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->withoutTrashed()],
            'status'                      => ['sometimes', Rule::enum(ProjectStatus::class)],
            'funding_type'                => ['required', Rule::enum(FundingType::class)],
            'supervisors_percent'         => ['nullable', 'decimal:0,2', 'min:0', 'max:100'],
            'opening_loss'                => ['nullable', 'decimal:0,2', 'min:0'],
            'start_date'                  => ['nullable', 'date_format:Y-m-d'],
            'end_date'                    => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'notes'                       => ['nullable', 'string', 'max:2000'],
            'supervisors'                 => ['nullable', 'array', 'max:50'],
            'supervisors.*.party_type'    => ['required', Rule::in(['member', 'employee', 'partner'])],
            'supervisors.*.party_id'      => ['required', 'integer'],
            'supervisors.*.share_percent' => ['required', 'decimal:0,2', 'gt:0', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required_without'                => 'اسم المشروع مطلوب.',
            'funding_type.required'                => 'اختر نوع تمويل المشروع.',
            'end_date.after_or_equal'              => 'تاريخ النهاية قبل تاريخ البداية.',
            'supervisors.*.party_id.required'      => 'اختر المشرف.',
            'supervisors.*.share_percent.required' => 'حصة المشرف مطلوبة.',
        ];
    }
}
