<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveRegionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'name'       => [$required, 'string', 'max:80', Rule::unique('std_regions', 'name')->withoutTrashed()->ignore($this->route('region'))],
            'is_active'  => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:999'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'اسم الولاية مطلوب.',
            'name.unique'   => 'الولاية مسجلة من قبل.',
        ];
    }
}
