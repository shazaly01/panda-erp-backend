<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAccountMappingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('key')) {
            $this->merge([
                'key' => strtolower(trim((string) $this->input('key'))),
            ]);
        }

        if ($this->filled('name')) {
            $this->merge([
                'name' => trim((string) $this->input('name')),
            ]);
        }
    }

    public function rules(): array
    {
        $branchId = $this->input('branch_id');

        return [
            'name' => ['required', 'string', 'max:255'],
            'key'  => [
                'required',
                'string',
                'min:3',
                'max:100',
                'regex:/^[a-z][a-z0-9_]*$/',
                Rule::unique('account_mappings', 'key')
                    ->where(function ($query) use ($branchId): void {
                        if ($branchId !== null && $branchId !== '') {
                            $query->where('branch_id', (int) $branchId);
                        } else {
                            $query->whereNull('branch_id');
                        }
                    })
                    ->whereNull('deleted_at'),
            ],
            'account_id' => [
                'required',
                'integer',
                'exists:accounts,id',
                // مفاتيح المجلّدات تُربط بحساب رئيسي، وباقي المفاتيح بحساب حركي
                function ($attribute, $value, $fail): void {
                    $account = Account::find($value);
                    $message = $account
                        ? AccountMapping::accountMismatchMessage((string) $this->input('key'), $account)
                        : null;
                    if ($message) {
                        $fail($message);
                    }
                },
            ],
            'branch_id' => ['nullable', 'integer', 'exists:cost_centers,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'       => 'الرجاء إدخال الاسم التوضيحي لمفتاح الربط.',
            'key.required'        => 'الرجاء إدخال المفتاح البرمجي (Key).',
            'key.regex'           => 'المفتاح البرمجي يجب أن يبدأ بحرف إنجليزي صغير ويحتوي فقط على أحرف إنجليزية صغيرة وأرقام وشرطة سفلية (_).',
            'key.unique'          => 'هذا المفتاح البرمجي مسجل مسبقاً، يرجى اختيار مفتاح آخر.',
            'account_id.required' => 'الرجاء اختيار الحساب المحاسبي المرتبط.',
            'account_id.exists'   => 'الحساب المحاسبي المختار غير موجود.',
        ];
    }
}
