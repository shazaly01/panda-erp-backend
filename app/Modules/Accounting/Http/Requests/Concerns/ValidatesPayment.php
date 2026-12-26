<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Requests\Concerns;

use App\Modules\Accounting\Rules\PeriodIsOpenRule;
use Illuminate\Validation\Rule;

/**
 * قواعد القبض والصرف المشتركة: تاريخ في سنة مفتوحة، وخزينة أو حساب بنكي واحد
 */
trait ValidatesPayment
{
    /**
     * @return array<string, array<int, mixed>>
     */
    protected function paymentRules(string $prefix = '', bool $withDate = true): array
    {
        return [
            ...($withDate ? ["{$prefix}date" => ['required', 'date_format:Y-m-d', new PeriodIsOpenRule()]] : []),
            "{$prefix}box_id"          => ['nullable', 'integer', Rule::exists('boxes', 'id')->withoutTrashed(), "required_without:{$prefix}bank_account_id", "prohibits:{$prefix}bank_account_id"],
            "{$prefix}bank_account_id" => ['nullable', 'integer', Rule::exists('bank_accounts', 'id')->withoutTrashed()],
            "{$prefix}branch_id"       => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->withoutTrashed()],
            "{$prefix}paper_ref"       => ['nullable', 'string', 'max:255'],
            "{$prefix}bank_ref_number" => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function paymentMessages(string $prefix = ''): array
    {
        return [
            "{$prefix}date.required"           => 'التاريخ مطلوب.',
            "{$prefix}box_id.required_without" => 'اختر الخزينة أو الحساب البنكي.',
            "{$prefix}box_id.prohibits"        => 'اختر الخزينة أو الحساب البنكي، لا الاثنين معاً.',
            "{$prefix}amount.required"         => 'المبلغ مطلوب.',
            "{$prefix}amount.min"              => 'المبلغ يجب أن يكون أكبر من صفر.',
        ];
    }
}
