<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Services;

use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Shareholding\Models\SurplusPolicy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class SurplusPolicyService
{
    public function __construct(
        protected ShareholdingInstaller $installer
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): SurplusPolicy
    {
        return DB::transaction(function () use ($data): SurplusPolicy {
            $policy = SurplusPolicy::create([
                ...collect($data)->except('lines')->all(),
                'created_by' => Auth::id(),
            ]);

            foreach (array_values($data['lines']) as $order => $line) {
                $policy->lines()->create([
                    'name'       => $line['name'],
                    'type'       => $line['type'],
                    'percent'    => $line['percent'],
                    'account_id' => $line['account_id'] ?? $this->installer->createFundAccount($line['name'])->id,
                    'sort_order' => $order + 1,
                ]);
            }

            return $policy->load('lines.account');
        });
    }

    /**
     * القوالب الجاهزة وحساباتها، ليبدأ منها المستخدم دون كتابة شيء
     *
     * @return array<int, array<string, mixed>>
     */
    public function templates(): array
    {
        $accounts = AccountMapping::query()
            ->with('account')
            ->where('key', 'like', 'shareholding_%')
            ->whereNull('branch_id')
            ->get()
            ->keyBy('key');

        return collect(config('shareholding.policy_templates'))
            ->map(fn (array $template, string $key): array => [
                'key'             => $key,
                'name'            => $template['name'],
                'members_percent' => $template['members_percent'],
                'lines'           => array_map(function (array $line) use ($accounts): array {
                    $account = $accounts->get($line['account_key'])?->account;

                    return [
                        'name'         => $line['name'],
                        'type'         => $line['type'],
                        'percent'      => $line['percent'],
                        'account_id'   => $account?->id,
                        'account_name' => $account ? "{$account->code} - {$account->name}" : null,
                    ];
                }, $template['lines']),
            ])
            ->values()
            ->all();
    }
}
