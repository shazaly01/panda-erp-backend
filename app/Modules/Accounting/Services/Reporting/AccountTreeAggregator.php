<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services\Reporting;

use App\Modules\Accounting\Enums\EntryStatus;
use App\Modules\Accounting\Models\Account;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * المرجع الموحّد لتجميع أرصدة شجرة الحسابات في التقارير (ميزان المراجعة، الميزانية، قائمة الدخل).
 *
 * القاعدة: رصيد أي حساب = قيوده المباشرة + مجموع أبنائه، سواء كان رئيسياً أو تفصيلياً،
 * فلا يسقط رصيد ابن تحت حساب مُعلَّم كتفصيلي (مثل الحسابات الأب لتوليد حسابات الصناديق والبنوك)،
 * ويتم التجميع في الذاكرة دون استعلام لكل حساب.
 */
class AccountTreeAggregator
{
    /**
     * شجرة الحسابات كاملة بالترتيب الشجري (الأب يسبق أبناءه)
     *
     * @return Collection<int, Account>
     */
    public function accounts(): Collection
    {
        return Account::defaultOrder()->get();
    }

    /**
     * مجاميع المدين والدائن للقيود المباشرة على كل حساب ضمن فترة (أو تراكمياً حتى تاريخ)، مفهرسة بمعرّف الحساب
     */
    public function lineTotals(bool $includeDrafts, string $toDate, ?string $fromDate = null): Collection
    {
        $statuses = $includeDrafts
            ? [EntryStatus::Posted->value, EntryStatus::Draft->value]
            : [EntryStatus::Posted->value];

        return DB::table('journal_entry_details as jed')
            ->join('journal_entries as je', 'je.id', '=', 'jed.journal_entry_id')
            ->whereIn('je.status', $statuses)
            ->whereNull('je.deleted_at')
            ->when(
                $fromDate,
                fn ($q) => $q->whereBetween('je.date', [$fromDate, $toDate]),
                fn ($q) => $q->where('je.date', '<=', $toDate)
            )
            ->selectRaw('jed.account_id, SUM(jed.debit) as total_debit, SUM(jed.credit) as total_credit')
            ->groupBy('jed.account_id')
            ->get()
            ->keyBy('account_id');
    }

    /**
     * بناء عُقد الشجرة بمجاميعها التراكمية وعمقها
     *
     * @param Collection<int, Account> $accounts بالترتيب الشجري
     * @param callable(Account): array{0: float, 1: float} $ownAmounts المدين والدائن المباشران المحسوبان للحساب
     * @return array<int, array{account: Account, id: int, parent_id: ?int, depth: int, own_debit: float, own_credit: float, debit: float, credit: float, has_children: bool}>
     *         مفهرسة بمعرّف الحساب وبالترتيب الشجري
     */
    public function build(Collection $accounts, callable $ownAmounts): array
    {
        $nodes = [];

        // 1. من الأعلى للأسفل: العمق والمبالغ المباشرة
        foreach ($accounts as $account) {
            [$ownDebit, $ownCredit] = $ownAmounts($account);
            $parentId = $account->parent_id && isset($nodes[$account->parent_id]) ? (int) $account->parent_id : null;

            $nodes[$account->id] = [
                'account'      => $account,
                'id'           => (int) $account->id,
                'parent_id'    => $account->parent_id ? (int) $account->parent_id : null,
                'depth'        => $parentId ? $nodes[$parentId]['depth'] + 1 : 1,
                'own_debit'    => (float) $ownDebit,
                'own_credit'   => (float) $ownCredit,
                'debit'        => (float) $ownDebit,
                'credit'       => (float) $ownCredit,
                'has_children' => false,
            ];

            if ($parentId) {
                $nodes[$parentId]['has_children'] = true;
            }
        }

        // 2. من الأسفل للأعلى: ترحيل مجموع كل حساب لأبيه
        foreach (array_reverse(array_keys($nodes)) as $id) {
            $parentId = $nodes[$id]['parent_id'];

            if ($parentId && isset($nodes[$parentId])) {
                $nodes[$parentId]['debit'] += $nodes[$id]['debit'];
                $nodes[$parentId]['credit'] += $nodes[$id]['credit'];
            }
        }

        return $nodes;
    }

    /**
     * مبالغ القيود المباشرة للحساب من نتيجة lineTotals
     *
     * @return callable(Account): array{0: float, 1: float}
     */
    public function fromLineTotals(Collection $lineTotals): callable
    {
        return function (Account $account) use ($lineTotals): array {
            $line = $lineTotals->get($account->id);

            return [
                $line ? (float) $line->total_debit : 0.0,
                $line ? (float) $line->total_credit : 0.0,
            ];
        };
    }

    /**
     * إبقاء العُقد غير الفارغة مع كل آبائها، فلا يظهر ابن بلا أبيه ولا فرع فارغ بالكامل
     *
     * @param array<int, array> $nodes
     * @param callable(array): bool $isEmpty
     * @return array<int, array> بالترتيب الشجري
     */
    public function withoutEmptyBranches(array $nodes, callable $isEmpty): array
    {
        $keep = [];

        foreach (array_reverse(array_keys($nodes)) as $id) {
            if (!empty($keep[$id]) || !$isEmpty($nodes[$id])) {
                $keep[$id] = true;

                $parentId = $nodes[$id]['parent_id'];
                if ($parentId && isset($nodes[$parentId])) {
                    $keep[$parentId] = true;
                }
            }
        }

        return array_filter($nodes, fn (array $node): bool => !empty($keep[$node['id']]));
    }
}
