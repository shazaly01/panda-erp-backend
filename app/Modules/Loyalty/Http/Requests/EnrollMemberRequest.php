<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Requests;

use App\Modules\Loyalty\Services\MemberService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * تسجيل عضو بثلاث خانات: الهاتف والاسم والشريحة. الاسم لا يلزم إن كان الهاتف لعميل مسجل
 */
class EnrollMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'phone'      => ['required', 'string', 'max:30'],
            'name'       => ['nullable', 'string', 'max:255'],
            'segment_id' => ['required', 'integer', Rule::exists('loy_segments', 'id')->where('is_active', true)->withoutTrashed()],
            'partner_id' => ['nullable', 'integer', Rule::exists('partners', 'id')->withoutTrashed()],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if ($v->errors()->has('phone')) {
                return;
            }

            $members = app(MemberService::class);
            $phone = $members->normalizePhone($this->input('phone'));

            if (! $members->isValidPhone($phone)) {
                $v->errors()->add('phone', 'رقم الهاتف غير صحيح. اكتب رقماً واحداً كاملاً.');
            } elseif (blank($this->input('name')) && $members->partnersWithPhone($phone)->isEmpty()) {
                $v->errors()->add('name', 'اكتب اسم العميل، فهذا الهاتف غير مسجل من قبل.');
            }
        });
    }

    public function attributes(): array
    {
        return ['phone' => 'الهاتف', 'name' => 'الاسم', 'segment_id' => 'الشريحة', 'partner_id' => 'العميل'];
    }
}
