<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services\Reporting;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\FiscalYear;

class BalanceSheetService
{
    /**
     * أنواع الحسابات الظاهرة في الميزانية
     */
    protected const BALANCE_SHEET_TYPES = [
        AccountType::ASSET,
        AccountType::LIABILITY,
        AccountType::EQUITY,
    ];

    public function __construct(
        protected AccountTreeAggregator $aggregator
    ) {}

    /**
     * استخراج الميزانية العمومية (المركز المالي) حتى تاريخ محدد
     */
    public function getBalanceSheet(string $asOfDate, bool $includeDrafts = false): array
    {
        // 1. الأرصدة التراكمية حتى تاريخ الميزانية، مجمّعة على الشجرة (الحساب = قيوده + أبناؤه)
        $lineTotals = $this->aggregator->lineTotals($includeDrafts, $asOfDate);
        $nodes = $this->aggregator->build($this->aggregator->accounts(), $this->aggregator->fromLineTotals($lineTotals));

        // 2. الإجماليات من القيود المباشرة لكل حساب حسب نوعه
        $totals = [
            AccountType::ASSET->value     => 0.0,
            AccountType::LIABILITY->value => 0.0,
            AccountType::EQUITY->value    => 0.0,
        ];
        $netProfit = 0.0; // صافي الربح التراكمي من الإيرادات والمصروفات حتى التاريخ

        foreach ($nodes as $node) {
            $type = $node['account']->type;
            $ownBalance = $this->signedBalance($type, $node['own_debit'], $node['own_credit']);

            if (isset($totals[$type->value])) {
                $totals[$type->value] += $ownBalance;
            } elseif ($type === AccountType::REVENUE) {
                $netProfit += $ownBalance;
            } elseif ($type === AccountType::EXPENSE) {
                $netProfit -= $ownBalance;
            }
        }

        // 3. فصل ربح السنة المالية الحالية عن أرباح السنوات السابقة غير المرحّلة
        $fiscalYear = $this->fiscalYearOf($asOfDate);
        $currentYearStart = $fiscalYear?->start_date?->toDateString() ?? substr($asOfDate, 0, 4) . '-01-01';
        $currentYearProfit = $this->profitBetween($includeDrafts, $currentYearStart, $asOfDate);

        // 4. أسطر العرض: حسابات الميزانية ذات الرصيد مع آبائها (إخفاء الأرصدة الصفرية والفروع الفارغة)
        $visible = $this->aggregator->withoutEmptyBranches(
            $nodes,
            fn (array $node): bool => !in_array($node['account']->type, self::BALANCE_SHEET_TYPES, true)
                || abs($this->nodeBalance($node)) < 0.005
        );

        $sections = [
            AccountType::ASSET->value     => [],
            AccountType::LIABILITY->value => [],
            AccountType::EQUITY->value    => [],
        ];

        foreach ($visible as $node) {
            $account = $node['account'];

            $sections[$account->type->value][] = [
                'id'               => $account->id,
                'parent_id'        => $account->parent_id,
                'depth'            => $node['depth'],
                'code'             => $account->code,
                'name'             => $account->name,
                'is_transactional' => $account->is_transactional,
                'balance'          => $this->nodeBalance($node),
            ];
        }

        // 5. الحسابات الختامية للميزانية
        $totalAssets = $totals[AccountType::ASSET->value];
        $totalLiabilities = $totals[AccountType::LIABILITY->value];
        $totalEquity = $totals[AccountType::EQUITY->value];
        $totalEquityWithProfit = $totalEquity + $netProfit;
        $totalLiabilitiesAndEquity = $totalLiabilities + $totalEquityWithProfit;

        return [
            'as_of_date' => $asOfDate,
            'summary' => [
                'total_assets'                 => $totalAssets,
                'total_liabilities'            => $totalLiabilities,
                'total_equity'                 => $totalEquity,
                'net_profit'                   => $netProfit, // = أرباح سنوات سابقة غير مرحّلة + ربح السنة الحالية
                'prior_years_profit'           => round($netProfit - $currentYearProfit, 4),
                'current_year_profit'          => $currentYearProfit,
                'current_year_start'           => $currentYearStart,
                'fiscal_year_name'             => $fiscalYear?->name,
                'total_equity_with_profit'     => $totalEquityWithProfit,
                'total_liabilities_and_equity' => $totalLiabilitiesAndEquity,
                'is_balanced'                  => round($totalAssets, 2) === round($totalLiabilitiesAndEquity, 2), // التأكد من توازن الميزانية
            ],
            'assets'      => $sections[AccountType::ASSET->value],
            'liabilities' => $sections[AccountType::LIABILITY->value],
            'equity'      => $sections[AccountType::EQUITY->value],
        ];
    }

    /**
     * السنة المالية التي يقع فيها التاريخ
     */
    protected function fiscalYearOf(string $date): ?FiscalYear
    {
        return FiscalYear::whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->orderByDesc('start_date')
            ->first();
    }

    /**
     * صافي الربح (الإيرادات - المصروفات) من القيود المباشرة خلال فترة
     */
    protected function profitBetween(bool $includeDrafts, string $fromDate, string $toDate): float
    {
        $lineTotals = $this->aggregator->lineTotals($includeDrafts, $toDate, $fromDate);
        if ($lineTotals->isEmpty()) {
            return 0.0;
        }

        $profit = 0.0;
        $accounts = Account::whereIn('id', $lineTotals->keys())
            ->whereIn('type', [AccountType::REVENUE->value, AccountType::EXPENSE->value])
            ->get(['id', 'type']);

        foreach ($accounts as $account) {
            $line = $lineTotals->get($account->id);
            $balance = $this->signedBalance($account->type, (float) $line->total_debit, (float) $line->total_credit);
            $profit += $account->type === AccountType::REVENUE ? $balance : -$balance;
        }

        return round($profit, 4);
    }

    /**
     * رصيد العقدة التراكمي حسب نوع حسابها
     */
    protected function nodeBalance(array $node): float
    {
        return $this->signedBalance($node['account']->type, $node['debit'], $node['credit']);
    }

    /**
     * الرصيد الصافي حسب نوع الحساب: الخصوم وحقوق الملكية والإيرادات دائنة، والأصول والمصروفات مدينة
     */
    protected function signedBalance(AccountType $type, float $debit, float $credit): float
    {
        return in_array($type, [AccountType::LIABILITY, AccountType::EQUITY, AccountType::REVENUE], true)
            ? $credit - $debit
            : $debit - $credit;
    }
}
