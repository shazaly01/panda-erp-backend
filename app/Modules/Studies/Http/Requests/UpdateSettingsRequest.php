<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Requests;

use App\Modules\Core\Support\PhoneNumber;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('whatsapp_phone')) {
            $this->merge(['whatsapp_phone' => PhoneNumber::normalize((string) $this->input('whatsapp_phone'), (string) config('studies.country_code'))]);
        }
    }

    public function rules(): array
    {
        return [
            'whatsapp_phone'             => ['nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! PhoneNumber::isValid((string) $value, (string) config('studies.country_code'))) {
                    $fail('رقم الواتساب غير صحيح.');
                }
            }],
            'app_url'                    => ['nullable', 'url:https', 'max:255'],
            'estimate_threshold_percent' => ['sometimes', 'required', 'decimal:0,2', 'min:0', 'max:100'],
            'disclaimer'                 => ['sometimes', 'required', 'string', 'max:1000'],
            'commission_notice'          => ['sometimes', 'required', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'app_url.url'                => 'رابط التطبيق غير صحيح، ويبدأ بـ https.',
            'disclaimer.required'        => 'نص التنبيه مطلوب، لأنه يظهر مع كل دراسة.',
            'commission_notice.required' => 'نص العمولة مطلوب، لأن المستخدم يجب أن يعرفها.',
        ];
    }
}
