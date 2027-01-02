<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'name'           => [$required, 'string', 'max:120', Rule::unique('std_items', 'name')->withoutTrashed()->ignore($this->route('item'))],
            'unit'           => [$required, 'string', 'max:40'],
            'follows_dollar' => ['sometimes', 'boolean'],
            'valid_days'     => ['sometimes', 'integer', 'min:1', 'max:365'],
            'notes'          => ['nullable', 'string', 'max:500'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $item = $this->route('item');

                // سعر الجوال لا يصير سعر كيلو بتغيير الكلمة
                if ($item !== null && $this->filled('unit') && $this->input('unit') !== $item->unit && $item->prices()->exists()) {
                    $validator->errors()->add('unit', 'للبند أسعار مسجلة بهذه الوحدة. أضف بنداً جديداً بالوحدة الأخرى.');
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'اسم البند مطلوب.',
            'name.unique'   => 'البند مسجل من قبل.',
            'unit.required' => 'وحدة البند مطلوبة.',
        ];
    }
}
