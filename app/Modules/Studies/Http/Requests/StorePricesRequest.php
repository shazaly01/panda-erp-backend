<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Requests;

use App\Modules\Studies\Enums\PriceStatus;
use App\Modules\Studies\Enums\PriceType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePricesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'prices'               => ['required', 'array', 'min:1', 'max:200'],
            'prices.*.item_id'     => ['required', 'integer', Rule::exists('std_items', 'id')->withoutTrashed()],
            'prices.*.region_id'   => ['nullable', 'integer', Rule::exists('std_regions', 'id')->withoutTrashed()],
            'prices.*.type'        => ['required', Rule::enum(PriceType::class)],
            // التقديري يحسبه النظام ولا يُكتب
            'prices.*.status'      => ['required', Rule::enum(PriceStatus::class)->except(PriceStatus::Estimated)],
            'prices.*.price'       => ['required', 'decimal:0,2', 'gt:0', 'max:999999999999'],
            'prices.*.price_date'  => ['sometimes', 'date_format:Y-m-d', 'before_or_equal:today'],
            'prices.*.supplier_id' => ['nullable', 'integer', Rule::exists('partners', 'id')->where('is_supplier', true)->withoutTrashed()],
            'prices.*.note'        => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'prices.required'                     => 'أضف سعراً واحداً على الأقل.',
            'prices.*.item_id.required'           => 'اختر البند.',
            'prices.*.price.required'             => 'اكتب السعر.',
            'prices.*.price.gt'                   => 'السعر يجب أن يكون أكبر من صفر.',
            'prices.*.price_date.before_or_equal' => 'لا يُسجل سعر بتاريخ قادم.',
            'prices.*.supplier_id.exists'         => 'المورد غير موجود.',
        ];
    }
}
