<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Custody;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CustodyCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $categoryId = $this->route('custody_category')?->id ?? $this->route('custody_category');

        return [
            'name' => ['required', 'string', 'max:150'],
            'code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('hr_custody_categories', 'code')->ignore($categoryId),
            ],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
