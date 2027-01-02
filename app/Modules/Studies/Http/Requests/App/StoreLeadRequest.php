<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Requests\App;

use App\Modules\Core\Support\PhoneNumber;
use App\Modules\Studies\Enums\StudyStatus;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLeadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('phone'))) {
            $this->merge(['phone' => PhoneNumber::normalize($this->input('phone'), (string) config('studies.country_code'))]);
        }
    }

    public function rules(): array
    {
        return [
            'uuid'      => ['required', 'uuid'],
            'study_id'  => ['required', 'integer', Rule::exists('std_studies', 'id')->where('status', StudyStatus::Published->value)->withoutTrashed()],
            'size_id'   => ['nullable', 'integer', Rule::exists('std_study_sizes', 'id')->where('study_id', $this->integer('study_id'))],
            'region_id' => ['required', 'integer', Rule::exists('std_regions', 'id')->where('is_active', true)->withoutTrashed()],
            'name'      => ['required', 'string', 'max:100'],
            'phone'     => ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! PhoneNumber::isValid((string) $value, (string) config('studies.country_code'))) {
                    $fail('رقم الهاتف غير صحيح.');
                }
            }],
            'materials' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'study_id.exists'  => 'الدراسة غير متاحة الآن.',
            'region_id.exists' => 'الولاية غير متاحة الآن.',
            'size_id.exists'   => 'الحجم تغيّر. افتح الدراسة من جديد.',
            'name.required'    => 'اكتب اسمك.',
            'phone.required'   => 'اكتب رقم هاتفك.',
        ];
    }
}
