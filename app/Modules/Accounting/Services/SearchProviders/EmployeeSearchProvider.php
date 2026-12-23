<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Services\SearchProviders;

use App\Modules\Accounting\Contracts\PartySearchProviderInterface;
use App\Modules\Accounting\DTO\PartySearchResult;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Accounting\Services\Subledger\SubledgerService;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;

class EmployeeSearchProvider implements PartySearchProviderInterface
{
    public function __construct(
        protected SubledgerService $subledgerService
    ) {}

    public function getKey(): string
    {
        return 'employee';
    }

    public function getLabel(): string
    {
        return 'موظف / سلف';
    }

    public function search(string $query, int $limit = 10, string $context = self::CONTEXT_ANY): array
    {
        // جلب حساب مراقبة سلف وعهد الموظفين من جدول الربط المحاسبي
        $mapping = AccountMapping::with('account')
            ->where('key', 'hr_employee_loans')
            ->whereNull('branch_id')
            ->first()
            ?? AccountMapping::with('account')->where('key', 'hr_employee_loans')->first();

        $accountId = $mapping?->account_id ? (int) $mapping->account_id : null;
        $accountDisplay = $mapping?->account
            ? "{$mapping->account->code} - {$mapping->account->name}"
            : 'سلف وعهد الموظفين';

        $employees = Employee::query()
            ->where(function ($q) use ($query) {
                $q->where('full_name', 'like', "%{$query}%")
                  ->orWhere('employee_number', 'like', "{$query}%")
                  ->orWhere('phone', 'like', "%{$query}%")
                  ->orWhere('barcode', $query);
            })
            ->orderBy('full_name')
            ->limit($limit)
            ->get();

        if ($employees->isEmpty()) {
            return [];
        }

        $balances = $this->subledgerService->balances(SubledgerType::EmployeeAdvance, $employees->pluck('id')->all());

        return $employees->map(function (Employee $employee) use ($accountId, $accountDisplay, $balances, $query, $context) {
            $code = $employee->employee_number ?: ($employee->barcode ?: (string) $employee->id);
            $balance = $balances[$employee->id] ?? 0.0;

            $status = $employee->status instanceof EmployeeStatus ? $employee->status : null;
            $statusLabel = $status && $status !== EmployeeStatus::InService ? $status->label() : null;

            return new PartySearchResult(
                key: "emp_{$employee->id}",
                code: (string) $code,
                name: $employee->full_name,
                typeKey: $this->getKey(),
                typeLabel: $this->getLabel(),
                badgeColor: 'purple',
                accountId: $accountId,
                partyType: Employee::class,
                partyId: (string) $employee->id,
                parentAccountName: $accountDisplay,
                statementType: 'employee',
                statementId: $employee->id,
                balance: $balance,
                balanceHint: $balance > 0 ? 'عليه' : ($balance < 0 ? 'له' : null),
                statusLabel: $statusLabel,
                disabled: $accountId === null,
                disabledReason: $accountId === null ? 'لم يُضبط حساب سلف الموظفين (hr_employee_loans) في التوجيه المحاسبي' : null,
                phone: $employee->phone,
                score: PartySearchResult::matchScore($query, [$employee->employee_number, $employee->barcode, $employee->phone], [$employee->full_name])
                    + ($context === self::CONTEXT_PAYMENT ? 10 : 0),
            );
        })->all();
    }
}
