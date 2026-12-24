<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Exception;

class AccountService
{
    /**
     * إنشاء حساب جديد
     */
    public function createAccount(array $data): Account
    {
        return DB::transaction(function () use ($data) {
            // تحديد المستوى (Level) بناءً على الأب
            $level = 1;
            if (isset($data['parent_id']) && $data['parent_id']) {
                $parent = Account::find($data['parent_id']);
                if ($parent) {
                    $level = $parent->level + 1;
                    $this->convertParentToGroup($parent);
                }
            }

            // التأكد من عدم تكرار الكود
            if (Account::where('code', $data['code'])->exists()) {
                throw ValidationException::withMessages([
                    'code' => ["كود الحساب ({$data['code']}) مستخدم بالفعل."]
                ]);
            }

            return Account::create([
                'name'                 => $data['name'],
                'code'                 => $data['code'],
                'parent_id'            => $data['parent_id'] ?? null,
                'currency_id'          => $data['currency_id'] ?? null,
                'nature'               => $data['nature'],           // مدين/دائن
                'type'                 => $data['type'],             // أصول/خصوم...
                'level'                => $level,
                'is_transactional'     => $data['is_transactional'] ?? true, // هل يقبل قيود؟
                // 🌟 تصحيح التناسق: إضافة حقل مركز التكلفة عند الإنشاء
                'requires_cost_center' => $data['requires_cost_center'] ?? false,
                'subledger_type'       => $data['subledger_type'] ?? null,
                'income_statement_section' => ($data['income_statement_section'] ?? null) ?: null,
                'is_active'            => $data['is_active'] ?? true,
                'description'          => $data['description'] ?? null,
            ]);
        });
    }

    /**
     * إضافة حساب فرعي تحت حساب حركي تجعله مجلّداً (حساب رئيسي) حتى لا تُسجَّل عليه مبالغ
     * تختفي عن أرصدة أبنائه. يُرفض ذلك إن كان الحساب يحمل قيوداً أو يعتمد عليه النظام كحساب حركي.
     */
    protected function convertParentToGroup(Account $parent): void
    {
        if (!$parent->is_transactional) {
            return;
        }

        $reason = match (true) {
            $parent->details()->exists()
                => 'عليه قيود مسجلة، أنشئ الحساب الفرعي تحت حساب رئيسي آخر أو انقل قيوده أولاً.',
            $parent->boxes()->exists() || $parent->bankAccounts()->exists() || $parent->warehouses()->exists()
                => 'مرتبط بخزينة أو حساب بنكي أو مستودع.',
            AccountMapping::where('account_id', $parent->id)->whereNotIn('key', AccountMapping::GROUP_ACCOUNT_KEYS)->exists()
                => 'مستخدم في التوجيه المحاسبي كحساب تُسجَّل عليه القيود الآلية.',
            default => null,
        };

        if ($reason !== null) {
            throw ValidationException::withMessages([
                'parent_id' => ["لا يمكن إضافة حساب فرعي تحت الحساب ({$parent->code} - {$parent->name}) لأنه حساب حركي {$reason}"]
            ]);
        }

        $parent->update(['is_transactional' => false]);
    }

    public function updateAccount(Account $account, array $data): Account
    {
        $hasTransactions = $account->details()->exists();

        if ($hasTransactions && isset($data['code']) && $data['code'] !== $account->code) {
             throw ValidationException::withMessages([
                'code' => ['لا يمكن تغيير كود حساب عليه عمليات مالية مسجلة.']
            ]);
        }

        // الحساب الذي يضم حسابات فرعية مجلّد ولا يصح أن يقبل قيوداً مباشرة
        if (!empty($data['is_transactional']) && !$account->is_transactional && $account->children()->exists()) {
            throw ValidationException::withMessages([
                'is_transactional' => ['لا يمكن جعل هذا الحساب حركياً لأنه يضم حسابات فرعية؛ تُسجَّل القيود على الحسابات الفرعية.']
            ]);
        }

        $currentSubledger = $account->subledger_type?->value;
        $newSubledger = array_key_exists('subledger_type', $data) ? ($data['subledger_type'] ?: null) : $currentSubledger;

        // يُسمح بتفعيل الدفتر المساعد على حساب قائم، ويُمنع إلغاؤه أو تغيير دوره بعد وجود حركات مرتبطة بأطراف
        if ($currentSubledger !== null && $newSubledger !== $currentSubledger && $hasTransactions) {
            throw ValidationException::withMessages([
                'subledger_type' => ['لا يمكن إلغاء أو تغيير دور الدفتر المساعد لحساب عليه حركات مالية مسجلة.']
            ]);
        }

        $account->update([
            'name'                 => $data['name'],
            'subledger_type'       => $newSubledger,
            // قسم قائمة الدخل تصنيف عرض فقط: يُعدّل بحرية حتى مع وجود حركات
            'income_statement_section' => array_key_exists('income_statement_section', $data)
                ? ($data['income_statement_section'] ?: null)
                : $account->income_statement_section,
            'description'          => $data['description'] ?? $account->description,
            'is_active'            => $data['is_active'] ?? $account->is_active,
            'nature'               => $data['nature'] ?? $account->nature,
            'type'                 => $data['type'] ?? $account->type,
            'is_transactional'     => isset($data['is_transactional']) ? (bool)$data['is_transactional'] : $account->is_transactional,
            'requires_cost_center' => isset($data['requires_cost_center']) ? (bool)$data['requires_cost_center'] : $account->requires_cost_center,
            'code'                 => (!$hasTransactions && isset($data['code'])) ? $data['code'] : $account->code,
        ]);

        return $account;
    }

    /**
     * حذف الحساب
     */
    public function deleteAccount(Account $account): bool
    {
        // 1. التحقق من وجود أبناء (Sub-Accounts)
        if ($account->children()->exists()) {
            throw ValidationException::withMessages([
                'account' => ["لا يمكن حذف الحساب ({$account->name}) لأنه حساب رئيسي يحتوي على حسابات فرعية."]
            ]);
        }

        // 2. التحقق من وجود قيود مالية (Transactions)
        if ($account->details()->exists()) {
            throw ValidationException::withMessages([
                'account' => ["لا يمكن حذف الحساب ({$account->name}) لوجود قيود مالية مرتبطة به. قم بتعطيله بدلاً من حذفه."]
            ]);
        }

        // 🌟 3. الحماية السيادية: التحقق من وجود ارتباط في إعدادات النظام (Account Mappings)
        $isMapped = DB::table('account_mappings')->where('account_id', $account->id)->exists();
        if ($isMapped) {
            throw ValidationException::withMessages([
                'account' => ["لا يمكن حذف الحساب ({$account->name}) لأنه مربوط كمفتاح أساسي (System Mapping) في إعدادات تشغيل الـ ERP. الرجاء فك الربط أولاً."]
            ]);
        }

        // 4. التحقق من الارتباطات الأخرى (خزائن، بنوك)
        // إذا كان هناك قيود في SQL ستمنع الحذف وترمي خطأ 500، وهو أمان إضافي ممتاز.

        return $account->delete();
    }

    /**
     * توليد كود تلقائي ذكي
     * النمط: ParentCode + 001 (ثلاث خانات)
     * مثال: الأب 101 -> الابن الأول 101001، الثاني 101002
     */
    public function generateCode(?int $parentId): string
    {
        // إذا لم يكن هناك أب، لا يمكن التوليد (لأن المستوى الأول يُدخل يدوياً عادة)
        if (!$parentId) {
            throw new Exception("يجب تحديد حساب رئيسي لتوليد كود فرعي.");
        }

        $parentAccount = Account::findOrFail($parentId);
        $parentCode = $parentAccount->code;

        // البحث عن آخر كود مستخدم تحت هذا الأب
        $lastChild = Account::where('parent_id', $parentId)
            ->orderByRaw('LENGTH(code) DESC') // لضمان الترتيب الصحيح للأطوال المختلفة
            ->orderBy('code', 'desc')
            ->first();

        if ($lastChild) {
            // استخراج الرقم الأخير وزيادته
            $parentLen = strlen($parentCode);
            $lastChildCode = $lastChild->code;

            // التأكد أن الكود يبدأ بكود الأب فعلاً (حماية من البيانات الفاسدة)
            if (str_starts_with($lastChildCode, $parentCode)) {
                $suffix = substr($lastChildCode, $parentLen); // نأخذ الجزء المضاف فقط

                if (is_numeric($suffix)) {
                    $nextSuffix = (int)$suffix + 1;
                    // إعادة التنسيق مع حشو أصفار (Padding) للحفاظ على الطول
                    $newSuffix = str_pad((string)$nextSuffix, strlen($suffix), '0', STR_PAD_LEFT);
                    return $parentCode . $newSuffix;
                }
            }
        }

        // إذا كان أول ابن، أو فشل التحليل السابق
        // نستخدم 3 خانات (001) ليعطينا سعة 999 حساب فرعي
        return $parentCode . '001';
    }
}
