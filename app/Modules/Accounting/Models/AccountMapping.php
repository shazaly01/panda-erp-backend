<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountMapping extends Model
{
    use SoftDeletes;

    /**
     * مفاتيح تُربط بحساب رئيسي (مجلّد) يُولَّد داخله حساب لكل خزينة أو بنك جديد،
     * بخلاف باقي المفاتيح التي تُربط بحساب حركي تُسجَّل عليه القيود مباشرة.
     */
    public const GROUP_ACCOUNT_KEYS = [
        'treasury_box_parent',
        'treasury_bank_parent',
    ];

    public static function expectsGroupAccount(string $key): bool
    {
        return in_array($key, self::GROUP_ACCOUNT_KEYS, true);
    }

    /**
     * رسالة الخطأ إن كان الحساب لا يناسب نوع المفتاح، وإلا null
     */
    public static function accountMismatchMessage(string $key, Account $account): ?string
    {
        if (self::expectsGroupAccount($key)) {
            return $account->is_transactional
                ? 'هذا المفتاح يُربط بحساب رئيسي تُنشأ داخله الحسابات آلياً، الرجاء اختيار حساب رئيسي غير حركي.'
                : null;
        }

        return $account->is_transactional
            ? null
            : 'لا يمكن التوجيه لحساب رئيسي، الرجاء اختيار حساب فرعي يقبل الحركات.';
    }

    protected $fillable = [
        'key',
        'account_id',
        'branch_id',
        'name',
        'is_system',
    ];

    protected $casts = [
        'is_system' => 'boolean',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
