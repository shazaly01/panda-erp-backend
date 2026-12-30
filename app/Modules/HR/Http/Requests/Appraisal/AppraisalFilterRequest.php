<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Requests\Appraisal;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * اليوم أو الشهر والقسم في شاشات التقييم، وسبب إعادة فتح النتيجة
 */
class AppraisalFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date'          => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'month'         => ['nullable', 'date_format:Y-m', 'before_or_equal:' . now()->format('Y-m')],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->withoutTrashed()],
            'reason'        => [$this->routeIs('hr.appraisals.reopen') ? 'required' : 'nullable', 'string', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return ['date' => 'اليوم', 'month' => 'الشهر', 'department_id' => 'القسم', 'reason' => 'السبب'];
    }

    public function day(): string
    {
        return $this->validated('date') ?? today()->toDateString();
    }

    public function month(): string
    {
        return $this->validated('month') ?? now()->format('Y-m');
    }

    public function departmentId(): ?int
    {
        $id = $this->validated('department_id');

        return $id === null ? null : (int) $id;
    }
}
