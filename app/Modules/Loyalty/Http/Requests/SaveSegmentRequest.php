<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveSegmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'name'       => [$required, 'string', 'max:100', Rule::unique('loy_segments', 'name')->ignore($this->route('segment'))->withoutTrashed()],
            'color'      => ['nullable', 'string', 'max:20'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'is_active'  => ['sometimes', 'boolean'],
            'notes'      => ['nullable', 'string', 'max:500'],
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'اسم الشريحة', 'color' => 'اللون', 'sort_order' => 'الترتيب', 'notes' => 'الملاحظات'];
    }
}
