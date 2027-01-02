<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Requests\App;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'fcm_token'   => ['required', 'string', 'max:512'],
            'platform'    => ['required', Rule::in(['android', 'ios'])],
            'app_version' => ['nullable', 'string', 'max:20'],
            'region_id'   => ['nullable', 'integer', Rule::exists('std_regions', 'id')->withoutTrashed()],
        ];
    }
}
