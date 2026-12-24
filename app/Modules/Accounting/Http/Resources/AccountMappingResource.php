<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Models\AccountMapping;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AccountMappingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'name'         => $this->name, // الاسم الظاهر (مثلاً: "الراتب الأساسي")
            'key'          => $this->key,  // المفتاح البرمجي (مثلاً: "hr_basic_salary")
            'is_system'    => (bool) $this->is_system,
            'branch_id'    => $this->branch_id,
            // المفتاح يُربط بحساب رئيسي (مجلّد) تُنشأ داخله الحسابات آلياً، لا بحساب حركي
            'expects_group_account' => AccountMapping::expectsGroupAccount((string) $this->key),

            // بيانات الحساب المرتبط حالياً (إذا وجد)
            'account_id'   => $this->account_id,
            'account_name' => $this->account ? $this->account->name : null,
            'account_code' => $this->account ? $this->account->code : null,

            'description'  => $this->description,
        ];
    }
}
