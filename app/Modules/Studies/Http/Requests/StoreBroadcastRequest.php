<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Requests;

use App\Modules\Studies\Enums\StudyStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBroadcastRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title'     => ['required', 'string', 'max:100'],
            'body'      => ['required', 'string', 'max:300'],
            'study_id'  => ['nullable', 'integer', Rule::exists('std_studies', 'id')->where('status', StudyStatus::Published->value)->withoutTrashed()],
            'region_id' => ['nullable', 'integer', Rule::exists('std_regions', 'id')->withoutTrashed()],
        ];
    }

    public function messages(): array
    {
        return [
            'title.required'  => 'اكتب عنوان الإشعار.',
            'body.required'   => 'اكتب نص الإشعار.',
            'study_id.exists' => 'الدراسة غير منشورة.',
        ];
    }
}
