<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services\Reporting;

class TrialBalanceService
{
    public function __construct(
        protected AccountTreeAggregator $aggregator
    ) {}

    /**
     * استخراج ميزان المراجعة حتى تاريخ معين
     */
    public function getTrialBalance(string $asOfDate, bool $includeDrafts = false): array
    {
        // 1. مجاميع القيود المباشرة لكل حساب تراكمياً حتى التاريخ، ثم تجميعها على الشجرة (الحساب = قيوده + أبناؤه)
        $lineTotals = $this->aggregator->lineTotals($includeDrafts, $asOfDate);
        $nodes = $this->aggregator->build($this->aggregator->accounts(), $this->aggregator->fromLineTotals($lineTotals));

        $reportData = [];
        $grandTotalDebit = 0;
        $grandTotalCredit = 0;

        foreach ($nodes as $node) {
            // المجاميع الكبرى = مجموع كل القيود المباشرة
            $grandTotalDebit += $node['own_debit'];
            $grandTotalCredit += $node['own_credit'];

            // لا نظهر الحسابات بلا حركة لتنظيف العرض
            if ($node['debit'] == 0 && $node['credit'] == 0) {
                continue;
            }

            $account = $node['account'];

            $reportData[] = [
                'id'               => $account->id,
                'parent_id'        => $account->parent_id,
                'depth'            => $node['depth'],
                'code'             => $account->code,
                'name'             => $account->name,
                'type'             => $account->type->label(),
                'nature'           => $account->nature->value,
                'is_transactional' => $account->is_transactional,
                'debit'            => $node['debit'],
                'credit'           => $node['credit'],
                'balance'          => $account->nature->value === 'debit'
                    ? ($node['debit'] - $node['credit'])
                    : ($node['credit'] - $node['debit']),
            ];
        }

        return [
            'as_of_date' => $asOfDate,
            'summary' => [
                'total_debit'  => $grandTotalDebit,
                'total_credit' => $grandTotalCredit,
                'is_balanced'  => round($grandTotalDebit, 2) === round($grandTotalCredit, 2),
            ],
            'accounts' => $reportData,
        ];
    }
}
