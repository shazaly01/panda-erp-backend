<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests\Table;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePosTableRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $terminalId = $this->input('pos_terminal_id');

        return [
            'pos_terminal_id' => [
                'required',
                'integer',
                Rule::exists('pos_terminals', 'id')->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
            'name' => [
                'required',
                'string',
                'max:80',
                Rule::unique('pos_tables', 'name')->where(
                    fn ($q) => $q->where('pos_terminal_id', $terminalId)->whereNull('deleted_at')
                ),
            ],
            'code' => ['nullable', 'string', 'max:30'],
            'section' => ['nullable', 'string', 'max:80'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'pos_terminal_id.required' => 'يجب تحديد نقطة البيع المرتبطة بالطاولة.',
            'pos_terminal_id.exists' => 'نقطة البيع المحددة غير موجودة.',
            'name.required' => 'اسم أو رقم الطاولة مطلوب.',
            'name.unique' => 'يوجد طاولة أخرى بنفس الاسم في نقطة البيع هذه.',
            'capacity.min' => 'سعة الطاولة يجب أن تكون 1 على الأقل.',
        ];
    }
}
