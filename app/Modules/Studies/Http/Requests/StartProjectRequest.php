<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Requests;

use App\Modules\Projects\Enums\FundingType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'                => ['required', 'string', 'max:150'],
            'size_id'             => ['required', 'integer', Rule::exists('std_study_sizes', 'id')->where('study_id', $this->route('study')->id)],
            'region_id'           => ['required', 'integer', Rule::exists('std_regions', 'id')->withoutTrashed()],
            'start_date'          => ['required', 'date_format:Y-m-d'],
            'funding_type'        => ['sometimes', Rule::enum(FundingType::class)],
            'supervisors_percent' => ['sometimes', 'required', 'decimal:0,2', 'min:0', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'       => 'اسم المشروع مطلوب.',
            'size_id.required'    => 'اختر الحجم.',
            'size_id.exists'      => 'الحجم لا يتبع هذه الدراسة.',
            'region_id.required'  => 'اختر الولاية.',
            'start_date.required' => 'حدد تاريخ البداية.',
        ];
    }
}
