<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Requests;

use App\Modules\Shareholding\Models\Member;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type'            => ['sometimes', Rule::in([Member::TYPE_PERSON, Member::TYPE_INSTITUTION])],
            'name'            => ['required', 'string', 'max:255'],
            'national_id'     => ['nullable', 'string', 'max:50', Rule::unique('shr_members', 'national_id')->ignore($this->route('member'))->withoutTrashed()],
            'phone'           => ['nullable', 'string', 'max:30'],
            'email'           => ['nullable', 'email', 'max:255'],
            'address'         => ['nullable', 'string', 'max:255'],
            'is_founder'      => ['sometimes', 'boolean'],
            'acceptance_ref'  => ['nullable', 'string', 'max:100'],
            'acceptance_date' => ['nullable', 'date_format:Y-m-d'],
            'employee_id'     => ['nullable', 'integer', Rule::exists('employees', 'id'), Rule::unique('shr_members', 'employee_id')->ignore($this->route('member'))],
            'partner_id'      => ['nullable', 'integer', Rule::exists('partners', 'id'), Rule::unique('shr_members', 'partner_id')->ignore($this->route('member'))],
            'notes'           => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'      => 'اسم المساهم مطلوب.',
            'national_id.unique' => 'الرقم الوطني مسجل لمساهم آخر.',
            'employee_id.unique' => 'الموظف مربوط بمساهم آخر.',
            'partner_id.unique'  => 'العميل مربوط بمساهم آخر.',
        ];
    }
}
