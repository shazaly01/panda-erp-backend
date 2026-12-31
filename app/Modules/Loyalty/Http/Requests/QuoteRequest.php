<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * سلة الكاشير قبل التحصيل، بنفس مفاتيح بنود الفاتورة
 */
class QuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'partner_id'     => ['nullable', 'integer', Rule::exists('partners', 'id')->withoutTrashed()],
            'invoice_id'     => ['nullable', 'integer', Rule::exists('sales_invoices', 'id')->withoutTrashed()],
            'offer_code'     => ['nullable', 'string', 'max:50'],
            'points_amount'  => ['nullable', 'numeric', 'min:0'],
            'exchange_rate'  => ['nullable', 'numeric', 'gt:0'],
            'discount_type'  => ['nullable', 'string', 'in:fixed,percentage'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'service_charge' => ['nullable', 'numeric', 'min:0'],
            'delivery_fee'   => ['nullable', 'numeric', 'min:0'],

            'items'                    => ['required', 'array', 'min:1', 'max:500'],
            'items.*.id'               => ['nullable', 'integer'],
            'items.*.product_id'       => ['required', 'integer', Rule::exists('inventory_products', 'id')->withoutTrashed()],
            'items.*.unit_id'          => ['nullable', 'integer'],
            'items.*.quantity'         => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price'       => ['required', 'numeric', 'min:0'],
            'items.*.discount_type'    => ['nullable', 'string', 'in:fixed,percentage'],
            'items.*.discount_value'   => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_rate'         => ['nullable', 'numeric', 'min:0'],
            'items.*.loyalty_offer_id' => ['nullable', 'integer'],
        ];
    }
}
