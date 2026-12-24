<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services\Reporting;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\IncomeStatementSection;
use App\Modules\Accounting\Models\Account;
use Illuminate\Support\Collection;

class IncomeStatementService
{
    public function __construct(
        protected AccountTreeAggregator $aggregator
    ) {}

    /**
     * استخراج قائمة الدخل (الأرباح والخسائر) لفترة محددة، بأقسام متعددة المراحل:
     * الإيرادات التشغيلية - تكلفة المبيعات = مجمل الربح، - المصروفات التشغيلية = الربح التشغيلي،
     * + الإيرادات الأخرى - المصروفات الأخرى = صافي الربح
     */
    public function getIncomeStatement(string $fromDate, string $toDate, bool $includeDrafts = false): array
    {
        // 1. الحركات خلال الفترة فقط (لا يوجد رصيد افتتاحي في قائمة الدخل)
        $lineTotals = $this->aggregator->lineTotals($includeDrafts, $toDate, $fromDate);
        $accounts = $this->aggregator->accounts();
        $ownAmounts = $this->aggregator->fromLineTotals($lineTotals);
        $sectionsOf = $this->effectiveSections($accounts);

        // 2. الإجماليات الكبرى من القيود المباشرة حسب نوع الحساب
        $nodes = $this->aggregator->build($accounts, $ownAmounts);
        $grandTotalRevenues = 0.0;
        $grandTotalExpenses = 0.0;

        foreach ($nodes as $node) {
            $type = $node['account']->type;

            if ($type === AccountType::REVENUE) {
                $grandTotalRevenues += $node['own_credit'] - $node['own_debit'];
            } elseif ($type === AccountType::EXPENSE) {
                $grandTotalExpenses += $node['own_debit'] - $node['own_credit'];
            }
        }

        // 3. الأقسام: شجرة مستقلة لكل قسم تضم حساباته فقط (مع آبائها)، ورصيدها باتجاه القسم
        $sections = [];
        $sectionTotals = [];

        foreach (IncomeStatementSection::ordered() as $section) {
            $sectionNodes = $this->aggregator->build(
                $accounts,
                fn (Account $account): array => ($sectionsOf[$account->id] ?? null) === $section
                    ? $ownAmounts($account)
                    : [0.0, 0.0]
            );

            $balanceOf = fn (array $node): float => $section->isRevenue()
                ? $node['credit'] - $node['debit']
                : $node['debit'] - $node['credit'];

            $total = 0.0;
            foreach ($sectionNodes as $node) {
                $total += $section->isRevenue()
                    ? $node['own_credit'] - $node['own_debit']
                    : $node['own_debit'] - $node['own_credit'];
            }

            $visible = $this->aggregator->withoutEmptyBranches(
                $sectionNodes,
                fn (array $node): bool => abs($balanceOf($node)) < 0.005
            );

            $sectionTotals[$section->value] = round($total, 4);
            $sections[] = [
                'key'        => $section->value,
                'label'      => $section->label(),
                'is_revenue' => $section->isRevenue(),
                'total'      => round($total, 4),
                'accounts'   => array_values(array_map(fn (array $node): array => $this->formatNode($node, $balanceOf($node)), $visible)),
            ];
        }

        $grossProfit = $sectionTotals[IncomeStatementSection::OperatingRevenue->value]
            - $sectionTotals[IncomeStatementSection::CostOfSales->value];
        $operatingProfit = $grossProfit - $sectionTotals[IncomeStatementSection::OperatingExpense->value];

        // 4. القوائم الحالية (إيرادات / مصروفات حسب النوع) للتوافق الخلفي
        $legacy = ['revenues' => [], 'expenses' => []];
        foreach ($nodes as $node) {
            $type = $node['account']->type;
            if (!in_array($type, [AccountType::REVENUE, AccountType::EXPENSE], true)) {
                continue;
            }

            // إخفاء الحسابات بلا حركة
            if ($node['debit'] == 0 && $node['credit'] == 0) {
                continue;
            }

            $balance = $type === AccountType::REVENUE
                ? $node['credit'] - $node['debit']
                : $node['debit'] - $node['credit'];

            $legacy[$type === AccountType::REVENUE ? 'revenues' : 'expenses'][] = $this->formatNode($node, $balance);
        }

        return [
            'period' => [
                'from_date' => $fromDate,
                'to_date'   => $toDate,
            ],
            'summary' => [
                'total_revenues'     => $grandTotalRevenues,
                'total_expenses'     => $grandTotalExpenses,
                'net_profit'         => $grandTotalRevenues - $grandTotalExpenses, // النتيجة النهائية
                'operating_revenue'  => $sectionTotals[IncomeStatementSection::OperatingRevenue->value],
                'cost_of_sales'      => $sectionTotals[IncomeStatementSection::CostOfSales->value],
                'gross_profit'       => round($grossProfit, 4),
                'operating_expenses' => $sectionTotals[IncomeStatementSection::OperatingExpense->value],
                'operating_profit'   => round($operatingProfit, 4),
                'other_revenue'      => $sectionTotals[IncomeStatementSection::OtherRevenue->value],
                'other_expenses'     => $sectionTotals[IncomeStatementSection::OtherExpense->value],
            ],
            'sections' => $sections,
            'revenues' => $legacy['revenues'],
            'expenses' => $legacy['expenses'],
        ];
    }

    /**
     * القسم الفعلي لكل حساب إيراد/مصروف: قسمه المضبوط، وإلا قسم أقرب جد يوافق نوعه، وإلا القسم الافتراضي لنوعه
     *
     * @param Collection<int, Account> $accounts بالترتيب الشجري
     * @return array<int, IncomeStatementSection> مفهرسة بمعرّف الحساب
     */
    protected function effectiveSections(Collection $accounts): array
    {
        $sections = [];

        foreach ($accounts as $account) {
            $fallback = IncomeStatementSection::fallbackFor($account->type);
            if ($fallback === null) {
                continue;
            }

            $own = $account->income_statement_section;
            $inherited = $sections[$account->parent_id] ?? null;

            $sections[$account->id] = match (true) {
                $own instanceof IncomeStatementSection && $own->accountType() === $account->type => $own,
                $inherited !== null && $inherited->accountType() === $account->type             => $inherited,
                default                                                                           => $fallback,
            };
        }

        return $sections;
    }

    protected function formatNode(array $node, float $balance): array
    {
        $account = $node['account'];

        return [
            'id'               => $account->id,
            'parent_id'        => $account->parent_id,
            'depth'            => $node['depth'],
            'code'             => $account->code,
            'name'             => $account->name,
            'is_transactional' => $account->is_transactional,
            'balance'          => $balance,
        ];
    }
}
