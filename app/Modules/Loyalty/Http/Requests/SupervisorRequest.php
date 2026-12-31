<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * رمز المشرف: وضعه بكلمة مرور صاحبه، أو استخدامه للموافقة على دفع بالنقاط
 */
class SupervisorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'setPin' => [
                'pin'      => ['required', 'string', 'regex:/^\d{4,8}$/', 'confirmed'],
                'password' => ['required', 'string'],
            ],
            'approve' => [
                'supervisor_id' => ['required', 'integer', Rule::exists('users', 'id')],
                'pin'           => ['required', 'string', 'max:8'],
                'member_id'     => ['required', 'integer', Rule::exists('loy_members', 'id')->where('is_active', true)->withoutTrashed()],
                'amount'        => ['required', 'numeric', 'gt:0', 'max:9999999999999'],
            ],
        };
    }

    public function messages(): array
    {
        return ['pin.regex' => 'الرمز السري من 4 إلى 8 أرقام.', 'pin.confirmed' => 'تأكيد الرمز غير مطابق.'];
    }

    public function attributes(): array
    {
        return ['pin' => 'الرمز السري', 'password' => 'كلمة المرور', 'supervisor_id' => 'المشرف', 'member_id' => 'العضو', 'amount' => 'المبلغ'];
    }
}
