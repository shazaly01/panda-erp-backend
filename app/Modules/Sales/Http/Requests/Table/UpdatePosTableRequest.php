<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests\Table;

use App\Modules\Sales\Models\PosTable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePosTableRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $table = $this->route('posTable');
        $tableId = $table instanceof PosTable ? $table->id : $table;
        $terminalId = $table instanceof PosTable
            ? $table->pos_terminal_id
            : $this->input('pos_terminal_id');

        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:80',
                Rule::unique('pos_tables', 'name')
                    ->ignore($tableId)
                    ->where(fn ($q) => $q->where('pos_terminal_id', $terminalId)->whereNull('deleted_at')),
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
            'name.required' => 'اسم أو رقم الطاولة مطلوب.',
            'name.unique' => 'يوجد طاولة أخرى بنفس الاسم في نقطة البيع هذه.',
            'capacity.min' => 'سعة الطاولة يجب أن تكون 1 على الأقل.',
        ];
    }
}
