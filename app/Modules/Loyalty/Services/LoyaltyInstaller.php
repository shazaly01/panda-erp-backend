<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Services\MappedAccountInstaller;
use App\Modules\Loyalty\Models\Level;
use App\Modules\Loyalty\Models\LoyaltySettings;
use Illuminate\Support\Facades\DB;

/**
 * تجهيز الموديول داخل شجرة حسابات العميل القائمة. آمن للتكرار
 */
class LoyaltyInstaller
{
    /** التزام على المنشأة بقيمة نقاط الأعضاء غير المصروفة */
    public const LIABILITY_KEY = 'loyalty_points_liability';

    /** مصروف برنامج الولاء */
    public const EXPENSE_KEY = 'loyalty_expense';

    public function __construct(
        protected MappedAccountInstaller $installer
    ) {}

    /**
     * @return array<string, array{account: Account, created: bool}>
     */
    public function install(string $liabilityParentCode, string $expenseParentCode): array
    {
        return DB::transaction(function () use ($liabilityParentCode, $expenseParentCode): array {
            LoyaltySettings::current();
            $this->installLevels();

            return $this->installer->install([
                self::LIABILITY_KEY => [
                    'name'        => 'نقاط ولاء مستحقة للعملاء',
                    'type'        => AccountType::LIABILITY,
                    'nature'      => AccountNature::Credit,
                    'parent_code' => $liabilityParentCode,
                ],
                self::EXPENSE_KEY => [
                    'name'        => 'مصروف ولاء العملاء',
                    'type'        => AccountType::EXPENSE,
                    'nature'      => AccountNature::Debit,
                    'parent_code' => $expenseParentCode,
                ],
            ]);
        });
    }

    /**
     * البرونزي وحده يعمل من البداية. الفضي والذهبي يفعّلهما العميل بعد كتابة حدّهما من مبيعاته هو
     */
    protected function installLevels(): void
    {
        if (Level::withTrashed()->exists()) {
            return;
        }

        foreach ([['برونزي', 1, true], ['فضي', 1.5, false], ['ذهبي', 2, false]] as [$name, $multiplier, $active]) {
            Level::create(['name' => $name, 'threshold' => 0, 'multiplier' => $multiplier, 'is_active' => $active]);
        }
    }
}
