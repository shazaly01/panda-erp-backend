<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Resources;

use App\Modules\Accounting\Models\VoucherDetail;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShareSubscriptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'number'           => $this->number,
            'member_id'        => $this->member_id,
            'member_name'      => $this->whenLoaded('member', fn () => $this->member->name),
            'member_number'    => $this->whenLoaded('member', fn () => $this->member->member_number),
            'date'             => $this->date->toDateString(),
            'shares_count'     => $this->shares_count,
            'shares_completed' => $this->when($this->hasAttribute('shares_completed'), fn () => (int) $this->shares_completed),
            'share_value'      => (float) $this->share_value,
            'shares_total'     => $this->sharesTotal(),
            'shares_paid'      => (float) $this->shares_paid,
            'entry_fee'        => (float) $this->entry_fee,
            'fee_paid'         => (float) $this->fee_paid,
            'remaining'        => round($this->sharesRemaining() + $this->feeRemaining(), 2),
            'opening_paid'     => (float) $this->opening_paid,
            'status'           => $this->status->value,
            'status_label'     => $this->status->label(),
            'notes'            => $this->notes,
            'payments'         => $this->whenLoaded('voucherLines', fn () => $this->voucherLines
                ->filter(fn (VoucherDetail $line): bool => $line->voucher !== null)
                ->map(fn (VoucherDetail $line): array => [
                    'voucher_id'     => $line->voucher_id,
                    'voucher_number' => $line->voucher->number,
                    'date'           => $line->voucher->date->toDateString(),
                    'amount'         => (float) $line->amount,
                    'description'    => $line->description,
                    'status'         => $line->voucher->status->value,
                ])->values()),
            'created_at'       => $this->created_at?->toDateTimeString(),
        ];
    }
}
