<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\EmployeeAction;

use Illuminate\Foundation\Http\FormRequest;

/**
 * سبب رفض القرار أو إلغائه
 */
class CloseEmployeeActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:255']];
    }

    public function attributes(): array
    {
        return ['reason' => 'السبب'];
    }
}
