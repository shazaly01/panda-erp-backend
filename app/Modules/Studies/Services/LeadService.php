<?php

declare(strict_types=1);

namespace App\Modules\Studies\Services;

use App\Modules\Studies\Enums\Fulfilment;
use App\Modules\Studies\Enums\LeadStatus;
use App\Modules\Studies\Models\Lead;
use App\Modules\Studies\Models\StudySettings;
use App\Modules\Studies\Models\StudySize;
use App\Modules\Studies\Models\SupplierTerms;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeadService
{
    /**
     * طلب من الهاتف. إعادة إرسال الرقم الفريد نفسه تعيد الطلب المسجل ولا تكرره
     *
     * @param array<string, mixed> $data
     */
    public function receive(array $data): Lead
    {
        $existing = Lead::withTrashed()->where('uuid', $data['uuid'])->first();
        if ($existing !== null) {
            return $existing;
        }

        $sizeName = isset($data['size_id']) ? StudySize::query()->whereKey($data['size_id'])->value('name') : null;

        try {
            return Lead::create($data + ['size_name' => $sizeName])->refresh();
        } catch (UniqueConstraintViolationException) {
            // وصل الإرسالان معاً وسبق أحدهما
            return Lead::withTrashed()->where('uuid', $data['uuid'])->firstOrFail();
        }
    }

    /** رابط محادثة الواتساب وفيها رقم الطلب، فيعرف الطرفان عمّ يتحدثان */
    public function whatsappUrl(Lead $lead): ?string
    {
        $phone = StudySettings::current()->whatsapp_phone;

        return $phone
            ? "https://wa.me/{$phone}?text=" . rawurlencode("السلام عليكم، عايز أسودن مشروع {$lead->study->name}. رقم طلبي {$lead->id}")
            : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(Lead $lead, array $data): Lead
    {
        return DB::transaction(function () use ($lead, $data): Lead {
            $lead = Lead::query()->lockForUpdate()->findOrFail($lead->id);
            $lead->fill($data + ['updated_by' => Auth::id()]);

            if (! array_key_exists('commission_amount', $data) && $lead->isDirty(['supplier_id', 'deal_amount', 'fulfilment'])) {
                $lead->commission_amount = $this->agreedCommission($lead);
            }

            $this->assertComplete($lead);
            $lead->save();

            return $lead->refresh();
        });
    }

    protected function agreedCommission(Lead $lead): ?float
    {
        if ($lead->fulfilment !== Fulfilment::Referral || $lead->supplier_id === null || $lead->deal_amount === null) {
            return null;
        }

        return SupplierTerms::query()->where('supplier_id', $lead->supplier_id)->first()?->commissionOn((float) $lead->deal_amount);
    }

    protected function assertComplete(Lead $lead): void
    {
        $isReferral = $lead->fulfilment === Fulfilment::Referral;
        $reached = fn (LeadStatus ...$statuses): bool => in_array($lead->status, $statuses, true);

        $errors = array_filter([
            'supplier_id'       => $isReferral && $lead->supplier_id === null && $reached(LeadStatus::Connected, LeadStatus::Bought, LeadStatus::CommissionPaid)
                ? 'اختر المورد الذي وصلت العميل به.' : null,
            'deal_amount'       => $lead->deal_amount === null && $reached(LeadStatus::Bought, LeadStatus::CommissionPaid)
                ? 'اكتب قيمة الشراء.' : null,
            'status'            => ! $isReferral && $reached(LeadStatus::CommissionPaid) ? 'البيع المباشر لا عمولة له من مورد.' : null,
            'commission_amount' => $isReferral && $lead->commission_amount === null && $reached(LeadStatus::CommissionPaid)
                ? 'اكتب العمولة، أو سجّل اتفاق العمولة مع المورد.' : null,
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $rows = Lead::query()->selectRaw('status, COUNT(*) as total, COALESCE(SUM(commission_amount), 0) as commission')->groupBy('status')->toBase()->get()->keyBy('status');

        return [
            'counts'          => collect(LeadStatus::cases())->mapWithKeys(fn (LeadStatus $s): array => [$s->value => (int) ($rows[$s->value]->total ?? 0)])->all(),
            'commission_due'  => (float) ($rows[LeadStatus::Bought->value]->commission ?? 0),
            'commission_paid' => (float) ($rows[LeadStatus::CommissionPaid->value]->commission ?? 0),
        ];
    }
}
