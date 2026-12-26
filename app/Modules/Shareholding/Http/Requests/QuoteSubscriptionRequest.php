<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * اشتراك قائم (subscription_id)، أو شراء جديد لم يُحفظ بعد
 */
class QuoteSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'subscription_id' => ['nullable', 'integer', Rule::exists('shr_subscriptions', 'id')->withoutTrashed()],
            'member_id'       => ['required_without:subscription_id', 'integer', Rule::exists('shr_members', 'id')->withoutTrashed()],
            'date'            => ['required_without:subscription_id', 'date_format:Y-m-d'],
            'shares_count'    => ['required_without:subscription_id', 'integer', 'min:1', 'max:1000000'],
            'amount'          => ['nullable', 'decimal:0,2', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'member_id.required_without'    => 'اختر المساهم.',
            'shares_count.required_without' => 'عدد الأسهم مطلوب.',
            'shares_count.min'              => 'عدد الأسهم يبدأ من 1.',
        ];
    }
}
