<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Services;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Accounting\Services\AccountMappingService;
use App\Modules\Accounting\Services\MappedAccountInstaller;
use Illuminate\Support\Facades\DB;

/**
 * حسابات موديول المساهمين داخل شجرة حسابات العميل القائمة
 */
class ShareholdingInstaller
{
    public function __construct(
        protected MappedAccountInstaller $installer,
        protected AccountMappingService $mappings
    ) {}

    /**
     * @return array<string, array{account: Account, created: bool}>
     */
    public function installAccounts(string $equityParentCode, string $liabilityParentCode): array
    {
        return DB::transaction(function () use ($equityParentCode, $liabilityParentCode): array {
            $equity = ['type' => AccountType::EQUITY, 'nature' => AccountNature::Credit, 'parent_code' => $equityParentCode];
            $liability = ['type' => AccountType::LIABILITY, 'nature' => AccountNature::Credit, 'parent_code' => $liabilityParentCode];

            $result = $this->installer->install([
                'shareholding_member_capital'     => ['name' => 'رأس مال المساهمين', 'subledger_type' => SubledgerType::ShareCapital->value] + $equity,
                'shareholding_legal_reserve'      => ['name' => 'الاحتياطي القانوني'] + $equity,
                'shareholding_general_reserve'    => ['name' => 'الاحتياطي العام'] + $equity,
                'shareholding_redemption_payable' => ['name' => 'أسهم مستردة مستحقة الدفع', 'subledger_type' => SubledgerType::ShareRedemption->value] + $liability,
                'shareholding_dividends_payable'  => ['name' => 'أرباح مستحقة للمساهمين', 'subledger_type' => SubledgerType::MemberDividend->value] + $liability,
                'shareholding_board_payable'      => ['name' => 'مكافأة مجلس الإدارة المستحقة'] + $liability,
                'shareholding_fund_cooperative'   => ['name' => 'دعم الحركة التعاونية'] + $liability,
                'shareholding_fund_training'      => ['name' => 'مال التدريب'] + $liability,
                'shareholding_fund_development'   => ['name' => 'مال التنمية'] + $liability,
                'shareholding_fund_media'         => ['name' => 'مال الإعلام'] + $liability,
            ]);

            // رسوم الدخول تدخل الاحتياطي القانوني ما لم يختر العميل حساباً آخر من شاشة التوجيه
            $result += $this->installEntryFees($result['shareholding_legal_reserve']['account']);

            return $result;
        });
    }

    /**
     * حساب لبند جديد في سياسة التوزيع، بجوار حسابات البنود القائمة
     */
    public function createFundAccount(string $name): Account
    {
        $sibling = Account::query()->with('parent')->findOrFail($this->mappings->getAccountId('shareholding_board_payable'));

        return $this->installer->createUnder((string) $sibling->parent?->code, [
            'name'   => $name,
            'type'   => AccountType::LIABILITY,
            'nature' => AccountNature::Credit,
        ]);
    }

    /**
     * @return array<string, array{account: Account, created: bool}>
     */
    protected function installEntryFees(Account $legalReserve): array
    {
        $key = 'shareholding_entry_fees';
        $mapping = AccountMapping::query()->whereNull('branch_id')->where('key', $key)->first();

        if ($mapping?->account) {
            return [$key => ['account' => $mapping->account, 'created' => false]];
        }

        $this->mappings->setMapping($key, $legalReserve->id, null, 'رسوم دخول الأعضاء');

        return [$key => ['account' => $legalReserve, 'created' => false]];
    }
}
