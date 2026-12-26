<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Contracts\VoucherSettleable;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Services\Subledger\PartyRegistry;
use App\Modules\Purchasing\Models\PurchaseBill;
use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VoucherDetailResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'amount'      => (float) $this->amount,
            'description' => $this->description,

            // بيانات الحساب (مهم جداً للمحاسب)
            'account'     => $this->whenLoaded('account', function () {
                return [
                    'id'   => $this->account->id,
                    'code' => $this->account->code,
                    'name' => $this->account->name,
                    // صيغة مفيدة للقوائم المنسدلة: "101001 - مصروفات كهرباء"
                    'full_name' => $this->account->code . ' - ' . $this->account->name,
                ];
            }),

            // مركز التكلفة (المشروع)
            'cost_center' => $this->whenLoaded('costCenter', function () {
                return [
                    'id'   => $this->costCenter->id,
                    'name' => $this->costCenter->name,
                ];
            }),

            // الطرف المساعد (عميل / مورد / موظف): ضروري حتى لا يضيع الطرف عند تعديل السند وإعادة حفظه
            'party_type'  => $this->party_type,
            'party_id'    => $this->party_id !== null ? (string) $this->party_id : null,
            'party'       => $this->whenLoaded('party', function () {
                if (! $this->party) {
                    return null;
                }

                $display = PartyRegistry::describe($this->party);

                return [
                    'type_key'       => PartyRegistry::keyOf((string) $this->party_type),
                    'id'             => $this->party->getKey(),
                    'code'           => $display['code'],
                    'name'           => $display['name'],
                    'statement_type' => $this->resolveStatementType(),
                ];
            }),

            // المستند المرجعي المسدد بهذا السطر (فاتورة مبيعات / مشتريات / سلفة ...)
            'reference_type'  => $this->reference_type,
            'reference_id'    => $this->reference_id,
            'reference_label' => $this->whenLoaded('reference', fn () => $this->resolveReferenceLabel()),
        ];
    }

    /**
     * نوع كشف الحساب المقابل للطرف على هذا السطر (يُستنتج من دور الحساب الرئيسي)
     */
    protected function resolveStatementType(): ?string
    {
        $role = $this->relationLoaded('account') ? $this->account?->subledger_type : null;

        return match ($role) {
            SubledgerType::Receivable      => 'customer',
            SubledgerType::Payable         => 'supplier',
            SubledgerType::EmployeeAdvance => 'employee',
            SubledgerType::ShareCapital,
            SubledgerType::ShareRedemption,
            SubledgerType::MemberDividend  => 'member',
            default                        => null,
        };
    }

    protected function resolveReferenceLabel(): ?string
    {
        $reference = $this->reference;

        return match (true) {
            $reference instanceof SalesInvoice => "فاتورة {$reference->invoice_number}",
            $reference instanceof PurchaseBill => "فاتورة شراء {$reference->bill_number}",
            $reference instanceof VoucherSettleable => $reference->settlementLabel(),
            $reference !== null                => class_basename($reference) . " #{$reference->getKey()}",
            default                            => null,
        };
    }
}
