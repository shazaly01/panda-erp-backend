<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SalaryRuleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $directAccount = $this->relationLoaded('account') ? $this->account : null;
        $mappedAccount = $this->relationLoaded('accountMapping') ? $this->accountMapping?->account : null;
        $resolvedAccount = $directAccount ?? $mappedAccount;

        $directCreditAccount = $this->relationLoaded('creditAccount') ? $this->creditAccount : null;
        $mappedCreditAccount = $this->relationLoaded('creditAccountMapping') ? $this->creditAccountMapping?->account : null;
        $resolvedCreditAccount = $directCreditAccount ?? $mappedCreditAccount;

        return [
            'id'   => $this->id,
            'name' => $this->name,
            'code' => $this->code,

            // تحويل الـ Enum إلى قيمته النصية للقراءة
            'category'        => $this->category?->value,
            'deduction_stage' => $this->deduction_stage?->value ?? 'pre_net',
            'type'            => $this->type?->value,

            // المصدر الآلي الذي تستقبل القاعدة مبالغه (أقساط السلف، الجزاءات، ...)
            'system_source'       => $this->system_source?->value,
            'system_source_label' => $this->system_source?->label(),

            // تحويل القيمة لرقم عشري لضمان الدقة
            'value' => $this->value !== null ? (float) $this->value : null,

            'percentage_of_code'         => $this->percentage_of_code,
            'formula_expression'         => $this->formula_expression,
            'account_id'                 => $this->account_id ?? $resolvedAccount?->id,
            'credit_account_id'          => $this->credit_account_id ?? $resolvedCreditAccount?->id,
            'account_mapping_key'        => $this->account_mapping_key,
            'credit_account_mapping_key' => $this->credit_account_mapping_key,

            // الشرائح المتدرجة (تظهر عند تحميل العلاقة لنوع bracket)
            'brackets' => $this->whenLoaded('brackets', function () {
                return $this->brackets->map(fn ($b): array => [
                    'id'           => $b->id,
                    'min_amount'   => (float) $b->min_amount,
                    'max_amount'   => $b->max_amount !== null ? (float) $b->max_amount : null,
                    'rate'         => (float) $b->rate,
                    'fixed_amount' => (float) $b->fixed_amount,
                    'sequence'     => (int) $b->sequence,
                ])->values()->all();
            }),

            // بيانات الحساب المحاسبي الأساسي / المدين (المباشر أولاً ثم الربط القديم)
            'account_details' => $resolvedAccount || $this->relationLoaded('account') || $this->relationLoaded('accountMapping')
                ? [
                    'mapping_name' => $this->relationLoaded('accountMapping') ? $this->accountMapping?->name : null,
                    'account_id'   => $resolvedAccount?->id,
                    'account_name' => $resolvedAccount?->name,
                    'account_code' => $resolvedAccount?->code,
                ]
                : null,

            // بيانات الحساب المحاسبي للطرف الدائن الخاص بمساهمات الشركة
            'credit_account_details' => $resolvedCreditAccount || $this->relationLoaded('creditAccount') || $this->relationLoaded('creditAccountMapping')
                ? [
                    'mapping_name' => $this->relationLoaded('creditAccountMapping') ? $this->creditAccountMapping?->name : null,
                    'account_id'   => $resolvedCreditAccount?->id,
                    'account_name' => $resolvedCreditAccount?->name,
                    'account_code' => $resolvedCreditAccount?->code,
                ]
                : null,

            'is_active'   => (bool) $this->is_active,
            'description' => $this->description,

            // يظهر الترتيب فقط إذا كانت القاعدة معروضة ضمن "هيكل راتب"
            'sequence' => $this->whenPivotLoaded('structure_rules', function () {
                return $this->pivot->sequence;
            }),
        ];
    }
}