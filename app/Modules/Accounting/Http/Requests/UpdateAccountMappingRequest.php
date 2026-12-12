<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\Account;
use Illuminate\Foundation\Http\FormRequest;

class UpdateAccountMappingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'account_id' => [
                'required',
                'integer',
                'exists:accounts,id',
                // قاعدة مخصصة لمنع اختيار الحسابات الرئيسية
                function ($attribute, $value, $fail): void {
                    $account = Account::find($value);
                    if ($account && !$account->is_transactional) {
                        $fail('لا يمكن التوجيه لحساب رئيسي، الرجاء اختيار حساب فرعي يقبل الحركات.');
                    }
                },
            ],
        ];
    }
}
