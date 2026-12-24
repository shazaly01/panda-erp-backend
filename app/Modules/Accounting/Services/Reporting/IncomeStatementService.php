<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services\Reporting;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\IncomeStatementSection;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use Illuminate\Support\Collection;

class IncomeStatementService
{
    /** مفتاح عمود الحركات غير الموزعة على مراكز تكلفة */
    public const COLUMN_UNASSIGNED = 'unassigned';

    /** مفتاح عمود الإجمالي */
    public const COLUMN_TOTAL = 'total';

    /** مفتاح عمود الحركات المسجلة مباشرة على المركز الأب عند تفصيله */
    public const COLUMN_DIRECT = 'direct';

    public function __construct(
        protected AccountTreeAggregator $aggregator
    ) {}

    /**
     * استخراج قائمة الدخل (الأرباح والخسائر) لفترة محددة، بأقسام متعددة المراحل:
     * الإيرادات التشغيلية - تكلفة المبيعات = مجمل الربح، - المصروفات التشغيلية = الربح التشغيلي،
     * + الإيرادات الأخرى - المصروفات الأخرى = صافي الربح
     *
     * @param int|null $costCenterId حصر القائمة في مركز تكلفة وكل المراكز التابعة له
     */
    public function getIncomeStatement(string $fromDate, string $toDate, bool $includeDrafts = false, ?int $costCenterId = null): array
    {
        // 1. الحركات خلال الفترة فقط (لا يوجد رصيد افتتاحي في قائمة الدخل)
        $costCenterIds = $costCenterId !== null ? CostCenter::subtreeIds($costCenterId) : null;
        $lineTotals = $this->aggregator->lineTotals($includeDrafts, $toDate, $fromDate, $costCenterIds);
        $accounts = $this->aggregator->accounts();
        $ownAmounts = $this->aggregator->fromLineTotals($lineTotals);
        $sectionsOf = $this->effectiveSections($accounts);

        // 2. الإجماليات والأقسام
        $statement = $this->computeStatement($accounts, $sectionsOf, $ownAmounts);

        // 3. الأقسام: شجرة مستقلة لكل قسم تضم حساباته فقط (مع آبائها)، ورصيدها باتجاه القسم
        $sections = [];
        foreach ($statement['sections'] as $sectionData) {
            /** @var IncomeStatementSection $section */
            $section = $sectionData['section'];
            $balanceOf = $this->balanceResolver($section);

            $visible = $this->aggregator->withoutEmptyBranches(
                $sectionData['nodes'],
                fn (array $node): bool => abs($balanceOf($node)) < 0.005
            );

            $sections[] = [
                'key'        => $section->value,
                'label'      => $section->label(),
                'is_revenue' => $section->isRevenue(),
                'total'      => $sectionData['total'],
                'accounts'   => array_values(array_map(fn (array $node): array => $this->formatNode($node, $balanceOf($node)), $visible)),
            ];
        }

        // 4. القوائم الحالية (إيرادات / مصروفات حسب النوع) للتوافق الخلفي
        $legacy = ['revenues' => [], 'expenses' => []];
        foreach ($statement['nodes'] as $node) {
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
            'cost_center' => $costCenterId !== null ? $this->formatCostCenter(CostCenter::withTrashed()->find($costCenterId)) : null,
            'summary'     => $statement['summary'],
            'sections'    => $sections,
            'revenues'    => $legacy['revenues'],
            'expenses'    => $legacy['expenses'],
        ];
    }

    /**
     * قائمة الدخل حسب مراكز التكلفة (مصفوفة): الصفوف حسابات أقسام القائمة، والأعمدة مراكز التكلفة
     * (المراكز الرئيسية، أو أبناء مركز محدد عند تفصيله) وكل عمود يجمع حركات المراكز التابعة له،
     * ثم عمود الحركات غير الموزعة ثم الإجمالي الذي يطابق قائمة الدخل العامة (أو قائمة المركز المُفصَّل).
     *
     * @param int|null $parentCostCenterId تفصيل مركز محدد إلى أبنائه المباشرين (null = المراكز الرئيسية)
     */
    public function getIncomeStatementByCostCenter(
        string $fromDate,
        string $toDate,
        bool $includeDrafts = false,
        ?int $parentCostCenterId = null
    ): array {
        $accounts = $this->aggregator->accounts();
        $sectionsOf = $this->effectiveSections($accounts);

        $centers = CostCenter::withTrashed()->defaultOrder()->get();
        $parent = $parentCostCenterId !== null ? $centers->firstWhere('id', $parentCostCenterId) : null;
        $columnOf = $this->resolveColumnKeys($centers, $parent);

        // 1. توزيع مجاميع حسابات الإيراد والمصروف على الأعمدة
        $amounts = [];
        $hasActivity = [];

        foreach ($this->aggregator->lineTotalsByCostCenter($includeDrafts, $toDate, $fromDate) as $row) {
            $accountId = (int) $row->account_id;
            if (!isset($sectionsOf[$accountId])) {
                continue;
            }

            $columnKey = $row->cost_center_id === null
                ? ($parent === null ? self::COLUMN_UNASSIGNED : null)
                : ($columnOf[(int) $row->cost_center_id] ?? null);

            if ($columnKey === null) {
                continue;
            }

            $debit = (float) $row->total_debit;
            $credit = (float) $row->total_credit;

            foreach ([$columnKey, self::COLUMN_TOTAL] as $key) {
                $amounts[$key][$accountId][0] = ($amounts[$key][$accountId][0] ?? 0.0) + $debit;
                $amounts[$key][$accountId][1] = ($amounts[$key][$accountId][1] ?? 0.0) + $credit;
            }

            if (abs($debit) + abs($credit) > 0.0001) {
                $hasActivity[$columnKey] = true;
            }
        }

        // 2. الأعمدة الظاهرة بترتيب الشجرة: المركز الأب مباشرةً، ثم المراكز ذات الحركة، ثم غير الموزع، ثم الإجمالي
        $columns = $this->buildColumns($centers, $parent, $hasActivity);
        $columnKeys = array_column($columns, 'key');

        // 3. احتساب القائمة لكل عمود
        $statements = [];
        foreach ($columnKeys as $key) {
            $statements[$key] = $this->computeStatement(
                $accounts,
                $sectionsOf,
                fn (Account $account): array => $amounts[$key][$account->id] ?? [0.0, 0.0]
            );
        }

        // 4. الأقسام: الحساب يظهر إن كان له رصيد في أي عمود، مع آبائه
        $sections = [];
        foreach (IncomeStatementSection::ordered() as $section) {
            $balanceOf = $this->balanceResolver($section);
            $totalNodes = $statements[self::COLUMN_TOTAL]['sections'][$section->value]['nodes'];

            $visible = $this->aggregator->withoutEmptyBranches(
                $totalNodes,
                function (array $node) use ($statements, $columnKeys, $section, $balanceOf): bool {
                    foreach ($columnKeys as $key) {
                        if (abs($balanceOf($statements[$key]['sections'][$section->value]['nodes'][$node['id']])) >= 0.005) {
                            return false;
                        }
                    }

                    return true;
                }
            );

            $totals = [];
            foreach ($columnKeys as $key) {
                $totals[$key] = $statements[$key]['sections'][$section->value]['total'];
            }

            $sections[] = [
                'key'        => $section->value,
                'label'      => $section->label(),
                'is_revenue' => $section->isRevenue(),
                'totals'     => $totals,
                'accounts'   => array_values(array_map(function (array $node) use ($statements, $columnKeys, $section, $balanceOf): array {
                    $row = $this->formatNode($node, 0.0);
                    unset($row['balance']);

                    $row['balances'] = [];
                    foreach ($columnKeys as $key) {
                        $row['balances'][$key] = round($balanceOf($statements[$key]['sections'][$section->value]['nodes'][$node['id']]), 4);
                    }

                    return $row;
                }, $visible)),
            ];
        }

        $summary = [];
        foreach ($columnKeys as $key) {
            $summary[$key] = $statements[$key]['summary'];
        }

        return [
            'period' => [
                'from_date' => $fromDate,
                'to_date'   => $toDate,
            ],
            'parent'         => $parent !== null ? $this->formatCostCenter($parent) : null,
            'columns'        => $columns,
            'sections'       => $sections,
            'summary'        => $summary,
            'has_unassigned' => !empty($hasActivity[self::COLUMN_UNASSIGNED]),
        ];
    }

    /**
     * احتساب القائمة كاملة من مبالغ مباشرة لكل حساب: العُقد العامة، عُقد ومجموع كل قسم، والملخص متعدد المراحل
     *
     * @param array<int, IncomeStatementSection> $sectionsOf
     * @param callable(Account): array{0: float, 1: float} $ownAmounts
     * @return array{nodes: array<int, array>, sections: array<string, array{section: IncomeStatementSection, nodes: array<int, array>, total: float}>, summary: array<string, float>}
     */
    protected function computeStatement(Collection $accounts, array $sectionsOf, callable $ownAmounts): array
    {
        // 1. الإجماليات الكبرى من القيود المباشرة حسب نوع الحساب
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

        // 2. شجرة مستقلة لكل قسم تضم حساباته فقط (مع آبائها)
        $sections = [];
        $sectionTotals = [];

        foreach (IncomeStatementSection::ordered() as $section) {
            $sectionNodes = $this->aggregator->build(
                $accounts,
                fn (Account $account): array => ($sectionsOf[$account->id] ?? null) === $section
                    ? $ownAmounts($account)
                    : [0.0, 0.0]
            );

            $total = 0.0;
            foreach ($sectionNodes as $node) {
                $total += $section->isRevenue()
                    ? $node['own_credit'] - $node['own_debit']
                    : $node['own_debit'] - $node['own_credit'];
            }

            $sectionTotals[$section->value] = round($total, 4);
            $sections[$section->value] = [
                'section' => $section,
                'nodes'   => $sectionNodes,
                'total'   => round($total, 4),
            ];
        }

        $grossProfit = $sectionTotals[IncomeStatementSection::OperatingRevenue->value]
            - $sectionTotals[IncomeStatementSection::CostOfSales->value];
        $operatingProfit = $grossProfit - $sectionTotals[IncomeStatementSection::OperatingExpense->value];

        return [
            'nodes'    => $nodes,
            'sections' => $sections,
            'summary'  => [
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
        ];
    }

    /**
     * عمود كل مركز تكلفة: المراكز الرئيسية (أو أبناء المركز المُفصَّل) أعمدة، وكل مركز تابع يُجمَّع في عمود جدّه ضمن المستوى المعروض.
     * المركز المُفصَّل نفسه يأخذ عمود "مباشر"، والمراكز خارج نطاقه لا عمود لها.
     *
     * @param Collection<int, CostCenter> $centers بالترتيب الشجري (الأب يسبق أبناءه)
     * @return array<int, string|null> مفهرسة بمعرّف المركز
     */
    protected function resolveColumnKeys(Collection $centers, ?CostCenter $parent): array
    {
        $columnOf = [];

        foreach ($centers as $center) {
            $id = (int) $center->id;
            $parentId = $center->parent_id !== null ? (int) $center->parent_id : null;

            if ($parent === null) {
                $columnOf[$id] = $parentId === null
                    ? "cc_{$id}"
                    : ($columnOf[$parentId] ?? "cc_{$id}");
                continue;
            }

            if ($id === (int) $parent->id) {
                $columnOf[$id] = self::COLUMN_DIRECT;
            } elseif ($parentId === (int) $parent->id) {
                $columnOf[$id] = "cc_{$id}";
            } else {
                $inherited = $parentId !== null ? ($columnOf[$parentId] ?? null) : null;
                $columnOf[$id] = $inherited !== self::COLUMN_DIRECT ? $inherited : null;
            }
        }

        return $columnOf;
    }

    /**
     * أعمدة المصفوفة الظاهرة (ما له حركة فقط) مع عمود الإجمالي دائماً
     *
     * @param Collection<int, CostCenter> $centers
     * @param array<string, bool> $hasActivity
     */
    protected function buildColumns(Collection $centers, ?CostCenter $parent, array $hasActivity): array
    {
        $parentIds = $centers->pluck('parent_id')->filter()->map(fn ($id): int => (int) $id)->flip();
        $columns = [];

        if ($parent !== null && !empty($hasActivity[self::COLUMN_DIRECT])) {
            $columns[] = [
                'key'            => self::COLUMN_DIRECT,
                'kind'           => 'direct',
                'cost_center_id' => (int) $parent->id,
                'code'           => $parent->code,
                'name'           => "{$parent->name} (مباشر)",
                'is_branch'      => (bool) $parent->is_branch,
                'is_deleted'     => $parent->trashed(),
                'has_children'   => false,
            ];
        }

        // الأعمدة بترتيب الشجرة؛ والمراكز اليتيمة (أبوها غير موجود) تُعامل كمراكز رئيسية لئلا تسقط حركاتها
        $centerIds = $centers->pluck('id')->map(fn ($id): int => (int) $id)->flip();

        foreach ($centers as $center) {
            $key = "cc_{$center->id}";
            $isColumnLevel = $parent === null
                ? $center->parent_id === null || !$centerIds->has((int) $center->parent_id)
                : (int) $center->parent_id === (int) $parent->id;

            if (!$isColumnLevel || empty($hasActivity[$key])) {
                continue;
            }

            $columns[] = [
                'key'            => $key,
                'kind'           => 'cost_center',
                'cost_center_id' => (int) $center->id,
                'code'           => $center->code,
                'name'           => $center->name,
                'is_branch'      => (bool) $center->is_branch,
                'is_deleted'     => $center->trashed(),
                'has_children'   => $parentIds->has((int) $center->id),
            ];
        }

        if ($parent === null && !empty($hasActivity[self::COLUMN_UNASSIGNED])) {
            $columns[] = [
                'key'            => self::COLUMN_UNASSIGNED,
                'kind'           => 'unassigned',
                'cost_center_id' => null,
                'code'           => null,
                'name'           => 'بدون مركز تكلفة',
                'is_branch'      => false,
                'is_deleted'     => false,
                'has_children'   => false,
            ];
        }

        $columns[] = [
            'key'            => self::COLUMN_TOTAL,
            'kind'           => 'total',
            'cost_center_id' => $parent !== null ? (int) $parent->id : null,
            'code'           => null,
            'name'           => 'الإجمالي',
            'is_branch'      => false,
            'is_deleted'     => false,
            'has_children'   => false,
        ];

        return $columns;
    }

    /**
     * رصيد العقدة باتجاه القسم (دائن - مدين للإيرادات، والعكس للمصروفات)
     *
     * @return callable(array): float
     */
    protected function balanceResolver(IncomeStatementSection $section): callable
    {
        return fn (array $node): float => $section->isRevenue()
            ? $node['credit'] - $node['debit']
            : $node['debit'] - $node['credit'];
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

    protected function formatCostCenter(?CostCenter $center): ?array
    {
        if ($center === null) {
            return null;
        }

        return [
            'id'         => (int) $center->id,
            'code'       => $center->code,
            'name'       => $center->name,
            'parent_id'  => $center->parent_id !== null ? (int) $center->parent_id : null,
            'is_deleted' => $center->trashed(),
        ];
    }
}
