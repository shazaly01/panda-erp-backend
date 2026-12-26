<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services\Subledger;

use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Models\Account;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * حارس الدفتر المساعد: يُستدعى عند حفظ أي سطر قيد من أي مسار (خدمة القيود، السندات، الرواتب، الفواتير)
 * فيستحيل أن يدخل سطر على حساب رئيسي بلا طرف أو بطرف من نوع لا يطابق دور الحساب.
 */
class SubledgerGuard
{
    /**
     * @param Model $line سطر قيد (JournalEntryDetail) أو سطر سند (VoucherDetail) يحمل account_id و party_type و party_id
     */
    public static function enforce(Model $line): void
    {
        // توحيد صيغة نوع الطرف قبل الحفظ (المفتاح المختصر يتحول للاسم الكامل المعتمد)
        if ($line->party_type !== null && $line->party_type !== '') {
            $line->party_type = PartyRegistry::normalize($line->party_type) ?? $line->party_type;
        } else {
            $line->party_type = null;
        }

        if ($line->party_type === null) {
            $line->party_id = null;
        }

        if ($line->exists && !$line->isDirty(['account_id', 'party_type', 'party_id'])) {
            return;
        }

        $account = Account::query()
            ->select(['id', 'code', 'name', 'subledger_type'])
            ->find($line->account_id);

        $role = $account?->subledger_type;

        if (!$role instanceof SubledgerType) {
            return;
        }

        $accountLabel = "{$account->code} - {$account->name}";
        $expectedClasses = $role->partyClasses();

        if ($line->party_type === null || $line->party_id === null || $line->party_id === '') {
            throw ValidationException::withMessages([
                'party' => ["الحساب ({$accountLabel}) حساب رئيسي لـ{$role->label()}، ويجب تحديد الطرف المساعد في السطر (ابحث عن العميل أو المورد أو الموظف بالاسم بدلاً من اختيار الحساب مباشرة)."],
            ]);
        }

        if (!in_array($line->party_type, $expectedClasses, true)) {
            throw ValidationException::withMessages([
                'party' => ["نوع الطرف المحدد لا يتوافق مع الحساب ({$accountLabel}) المخصص لـ{$role->label()}."],
            ]);
        }

        if (PartyRegistry::find($line->party_type, $line->party_id) === null) {
            throw ValidationException::withMessages([
                'party' => ["الطرف المحدد على الحساب ({$accountLabel}) غير موجود في النظام."],
            ]);
        }
    }
}
