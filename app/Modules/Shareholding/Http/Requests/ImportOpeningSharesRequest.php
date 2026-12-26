<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Requests;

use App\Modules\Accounting\Rules\PeriodIsOpenRule;
use App\Modules\Accounting\Rules\PostableAccountRule;
use App\Modules\Shareholding\Models\Member;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportOpeningSharesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'as_of'                  => ['required', 'date_format:Y-m-d', new PeriodIsOpenRule()],
            'offset_account_id'      => ['required', 'integer', Rule::exists('accounts', 'id')->withoutTrashed(), new PostableAccountRule()],
            'members'                => ['required', 'array', 'min:1', 'max:2000'],
            'members.*.member_id'    => ['nullable', 'integer', 'distinct', Rule::exists('shr_members', 'id')->withoutTrashed()],
            'members.*.type'         => ['sometimes', Rule::in([Member::TYPE_PERSON, Member::TYPE_INSTITUTION])],
            'members.*.name'         => ['required_without:members.*.member_id', 'nullable', 'string', 'max:255'],
            'members.*.national_id'  => ['nullable', 'string', 'max:50', 'distinct', Rule::unique('shr_members', 'national_id')->withoutTrashed()],
            'members.*.phone'        => ['nullable', 'string', 'max:30'],
            'members.*.address'      => ['nullable', 'string', 'max:255'],
            'members.*.is_founder'   => ['sometimes', 'boolean'],
            'members.*.date'         => ['required', 'date_format:Y-m-d'],
            'members.*.shares_count' => ['required', 'integer', 'min:1', 'max:1000000'],
            'members.*.share_value'  => ['required', 'decimal:0,2', 'min:0.01'],
            'members.*.paid_amount'  => ['nullable', 'decimal:0,2', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'as_of.required'                  => 'تاريخ الرصيد الافتتاحي مطلوب.',
            'offset_account_id.required'      => 'اختر الحساب المسجل فيه رأس المال حالياً.',
            'members.*.name.required_without' => 'اسم المساهم مطلوب.',
            'members.*.date.required'         => 'تاريخ شراء الأسهم مطلوب.',
            'members.*.shares_count.required' => 'عدد الأسهم مطلوب.',
            'members.*.share_value.required'  => 'قيمة السهم مطلوبة.',
        ];
    }
}
