<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Requests;

use App\Modules\Loyalty\Enums\ApprovalMode;
use App\Modules\Loyalty\Enums\LevelBasis;
use App\Modules\Loyalty\Models\LoyaltySettings;
use App\Modules\Loyalty\Services\LiabilityService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'points_enabled'         => ['sometimes', 'boolean'],
            'earn_amount'            => ['sometimes', 'numeric', 'gt:0', 'max:9999999999999'],
            'earn_points'            => ['sometimes', 'numeric', 'gt:0', 'max:999999'],
            'point_value'            => ['sometimes', 'numeric', 'gt:0', 'max:99999999999'],
            'earn_on_credit'         => ['sometimes', 'boolean'],
            'daily_earning_invoices' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'expiry_months'          => ['nullable', 'integer', 'min:1', 'max:120'],

            'max_redeem_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'min_redeem_points'  => ['sometimes', 'numeric', 'min:0', 'max:99999999999'],
            'approval_mode'      => ['sometimes', Rule::enum(ApprovalMode::class)],
            'approval_above'     => ['nullable', 'required_if:approval_mode,' . ApprovalMode::Above->value, 'numeric', 'min:0'],

            'level_basis'         => ['sometimes', Rule::enum(LevelBasis::class)],
            'level_period_months' => ['nullable', 'integer', 'min:1', 'max:120'],

            'transfer_min_days' => ['sometimes', 'integer', 'min:0', 'max:3650'],
            'cost_center_id'    => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->withoutTrashed()],
        ];
    }

    /**
     * قيد الولاء اليومي يُرفض إن كان حساب المصروف يتطلب مركز تكلفة، فنطلبه هنا لا بعد أن يتوقف القيد
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $costCenterId = $this->has('cost_center_id') ? $this->input('cost_center_id') : LoyaltySettings::current()->cost_center_id;

            if (empty($costCenterId) && app(LiabilityService::class)->needsCostCenter()) {
                $v->errors()->add('cost_center_id', 'حساب مصروف الولاء يتطلب مركز تكلفة. اختر مركزاً.');
            }
        });
    }

    public function attributes(): array
    {
        return [
            'earn_amount'            => 'مبلغ الشراء',
            'earn_points'            => 'النقاط المكتسبة',
            'point_value'            => 'قيمة النقطة',
            'daily_earning_invoices' => 'أقصى فواتير في اليوم',
            'expiry_months'          => 'مدة صلاحية النقاط',
            'max_redeem_percent'     => 'أقصى نسبة تُدفع بالنقاط',
            'min_redeem_points'      => 'أقل نقاط للصرف',
            'approval_mode'          => 'موافقة المشرف',
            'approval_above'         => 'المبلغ الذي تلزم الموافقة فوقه',
            'level_basis'            => 'أساس المستوى',
            'level_period_months'    => 'مدة حساب المستوى',
            'transfer_min_days'      => 'المدة بين النقل والنقل',
            'cost_center_id'         => 'مركز التكلفة',
        ];
    }
}
