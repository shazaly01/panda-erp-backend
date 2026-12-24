<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Rules;

use App\Modules\Accounting\Models\Account;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * الحساب يقبل التسجيل عليه مباشرة في القيود والسندات اليدوية:
 * حساب حركي نشط وليس مجلّداً يجمع حسابات أخرى (مثل "النقدية بالصناديق" التي تضم الخزائن).
 * التسجيل على المجلّد يُخفي المبلغ عن رصيد كل حساب داخله.
 */
class PostableAccountRule implements ValidationRule
{
    /**
     * @param bool $requireActive رفض الحساب المعطّل (للقيود والسندات)، ويُعطَّل عند ربط حساب ببنك قد يكون معطّلاً
     */
    public function __construct(
        protected bool $requireActive = true
    ) {}

    /**
     * @param  \Closure(string): \Illuminate\Translation\PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $account = Account::query()->find($value, ['id', 'code', 'name', 'is_transactional', 'is_active']);

        // عدم الوجود تتولاه قاعدة exists
        if (!$account) {
            return;
        }

        if (!$account->is_transactional || Account::query()->where('parent_id', $account->id)->exists()) {
            $fail("الحساب ({$account->code} - {$account->name}) حساب رئيسي يجمع حسابات أخرى، اختر الحساب الفرعي المقصود منه.");
            return;
        }

        if ($this->requireActive && !$account->is_active) {
            $fail("الحساب ({$account->code} - {$account->name}) معطّل ولا يقبل قيوداً جديدة.");
        }
    }
}
