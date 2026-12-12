<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests\Table;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TransferTableOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'target_table_id' => [
                'required',
                'integer',
                Rule::exists('pos_tables', 'id')->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'target_table_id.required' => 'يجب تحديد الطاولة المستهدفة للنقل.',
            'target_table_id.exists' => 'الطاولة المستهدفة غير موجودة بالنظام.',
        ];
    }
}
