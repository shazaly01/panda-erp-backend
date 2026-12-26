<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * إضافة حسابات موديول اختياري إلى شجرة قائمة وربطها بمفاتيحها.
 * آمن للتكرار: المفتاح المربوط من قبل لا يُمس، ولا يُعدَّل أي حساب موجود.
 */
class MappedAccountInstaller
{
    public function __construct(
        protected AccountService $accounts,
        protected AccountMappingService $mappings
    ) {}

    /**
     * @param array<string, array{name: string, type: AccountType, nature: AccountNature, parent_code: string, subledger_type?: string, description?: string}> $definitions مفتاح التوجيه => تعريف الحساب
     * @return array<string, array{account: Account, created: bool}>
     */
    public function install(array $definitions): array
    {
        return DB::transaction(function () use ($definitions): array {
            $result = [];

            foreach ($definitions as $key => $definition) {
                $mapping = AccountMapping::withTrashed()->whereNull('branch_id')->where('key', $key)->first();

                if ($mapping !== null && ! $mapping->trashed() && $mapping->account) {
                    $result[$key] = ['account' => $mapping->account, 'created' => false];
                    continue;
                }

                if ($mapping?->trashed()) {
                    $mapping->restore();
                }

                $account = $this->createUnder($definition['parent_code'], $definition);
                $this->mappings->setMapping($key, $account->id, null, $definition['name']);
                $result[$key] = ['account' => $account, 'created' => true];
            }

            return $result;
        });
    }

    /**
     * حساب حركي جديد تحت حساب رئيسي قائم، بأول كود متاح
     *
     * @param array{name: string, type: AccountType, nature: AccountNature, subledger_type?: string, description?: string} $definition
     */
    public function createUnder(string $parentCode, array $definition): Account
    {
        $parent = Account::query()->where('code', $parentCode)->first();

        if ($parent === null || $parent->type !== $definition['type'] || $parent->is_transactional) {
            throw ValidationException::withMessages([
                'parent_code' => ["لا يوجد حساب رئيسي مناسب بالكود ({$parentCode}) لإنشاء حساب ({$definition['name']}) تحته."],
            ]);
        }

        return $this->accounts->createAccount([
            'name'           => $definition['name'],
            'code'           => $this->freeCode($parent),
            'parent_id'      => $parent->id,
            'type'           => $definition['type'],
            'nature'         => $definition['nature'],
            'subledger_type' => $definition['subledger_type'] ?? null,
            'description'    => $definition['description'] ?? null,
        ]);
    }

    /**
     * الكود يظل محجوزاً في قاعدة البيانات حتى بعد حذف الحساب، فنتجاوزه
     */
    protected function freeCode(Account $parent): string
    {
        $code = $this->accounts->generateCode($parent->id);

        while (Account::withTrashed()->where('code', $code)->exists()) {
            $suffix = substr($code, strlen($parent->code));
            $code = $parent->code . str_pad((string) ((int) $suffix + 1), strlen($suffix), '0', STR_PAD_LEFT);
        }

        return $code;
    }
}
