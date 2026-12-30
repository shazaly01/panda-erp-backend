<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\EmployeeAction;

use App\Modules\HR\Enums\EmployeeActionStatus;
use App\Modules\HR\Enums\EmployeeActionType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * تصفية سجل القرارات الوظيفية
 */
class EmployeeActionFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search'   => ['nullable', 'string', 'max:100'],
            'type'     => ['nullable', Rule::enum(EmployeeActionType::class)],
            'status'   => ['nullable', Rule::enum(EmployeeActionStatus::class)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
