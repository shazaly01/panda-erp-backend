<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Requests;

use App\Modules\Shareholding\Enums\RequestType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMembershipRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type'         => ['required', Rule::enum(RequestType::class)],
            'member_id'    => ['required', 'integer', Rule::exists('shr_members', 'id')->withoutTrashed()],
            'to_member_id' => ['required_if:type,transfer', 'nullable', 'integer', 'different:member_id', Rule::exists('shr_members', 'id')->withoutTrashed()],
            'shares_count' => ['required_if:type,transfer', 'nullable', 'integer', 'min:1'],
            'request_date' => ['required', 'date_format:Y-m-d'],
            'reason'       => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'member_id.required'       => 'اختر المساهم.',
            'to_member_id.required_if' => 'اختر المساهم الذي يستلم الأسهم.',
            'to_member_id.different'   => 'لا يتنازل المساهم لنفسه.',
            'shares_count.required_if' => 'عدد الأسهم المتنازل عنها مطلوب.',
        ];
    }
}
