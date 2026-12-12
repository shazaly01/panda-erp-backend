<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests\Table;

use Illuminate\Foundation\Http\FormRequest;

class BulkGeneratePosTablesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'count' => ['required', 'integer', 'min:1', 'max:100'],
            'prefix' => ['nullable', 'string', 'max:40'],
            'start_number' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'section' => ['nullable', 'string', 'max:80'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'count.required' => 'يرجى تحديد عدد الطاولات المراد توليدها.',
            'count.min' => 'الحد الأدنى لتوليد الطاولات هو طاولة واحدة.',
            'count.max' => 'الحد الأقصى لتوليد الطاولات دفعة واحدة هو 100 طاولة.',
        ];
    }
}
