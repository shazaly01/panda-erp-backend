<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SettleProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'fiscal_year_id' => ['required', 'integer', Rule::exists('fiscal_years', 'id')->withoutTrashed()],
        ];
    }

    public function messages(): array
    {
        return [
            'fiscal_year_id.required' => 'اختر السنة المالية.',
        ];
    }
}
