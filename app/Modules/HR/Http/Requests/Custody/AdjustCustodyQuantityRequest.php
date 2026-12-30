<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Custody;

use App\Modules\HR\Enums\CustodyCondition;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * add: كمية جديدة تُضاف لما في المخزن. correct: الكمية الكلية الصحيحة بدل المسجلة بالخطأ
 */
class AdjustCustodyQuantityRequest extends FormRequest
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
        return [
            'mode' => ['required', 'string', Rule::in(['add', 'correct'])],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'condition' => ['nullable', 'string', Rule::in(CustodyCondition::values())],
            'action_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
