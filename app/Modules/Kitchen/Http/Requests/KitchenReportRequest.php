<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class KitchenReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date_from'      => ['nullable', 'date'],
            'date_to'        => ['nullable', 'date', 'after_or_equal:date_from'],
            'cost_center_id' => ['nullable', 'integer'],
            'section_id'     => ['nullable', 'integer'],
            'cook_id'        => ['nullable', 'integer'],
            'group_by'       => ['nullable', Rule::in(['cook', 'section'])],
            'per_page'       => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function attributes(): array
    {
        return ['date_from' => 'من تاريخ', 'date_to' => 'إلى تاريخ'];
    }
}
