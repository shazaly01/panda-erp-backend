<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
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
                // مفاتيح المجلّدات تُربط بحساب رئيسي، وباقي المفاتيح بحساب حركي
                function ($attribute, $value, $fail): void {
                    $account = Account::find($value);
                    $mapping = AccountMapping::find($this->route('id'));
                    $message = $account && $mapping
                        ? AccountMapping::accountMismatchMessage($mapping->key, $account)
                        : null;
                    if ($message) {
                        $fail($message);
                    }
                },
            ],
        ];
    }
}
