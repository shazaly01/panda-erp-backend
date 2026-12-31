<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Requests;

use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Loyalty\Enums\DiscountType;
use App\Modules\Loyalty\Enums\OfferAudience;
use App\Modules\Loyalty\Enums\OfferType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * عرض سعر: targets. هدية: buy_items وgift. السطر صنف أو تصنيف، أو فارغ من الاثنين فيعني أي صنف
 */
class SaveOfferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * تاريخ النهاية بلا وقت يعني آخر ذلك اليوم لا أوله
     */
    protected function prepareForValidation(): void
    {
        $endsAt = $this->input('ends_at');

        if (is_string($endsAt) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $endsAt) === 1) {
            $this->merge(['ends_at' => Carbon::parse($endsAt)->endOfDay()->format('Y-m-d H:i:s')]);
        }

        // السطر الفارغ يعني «أي صنف»، وبلا مفاتيحه يُسقطه التحقق
        foreach (['targets', 'buy_items'] as $key) {
            if (is_array($this->input($key))) {
                $this->merge([$key => array_map(
                    fn ($row) => is_array($row) ? $row + ['product_id' => null, 'category_id' => null, 'product_unit_id' => null] : $row,
                    array_values($this->input($key))
                )]);
            }
        }
    }

    public function rules(): array
    {
        $isPrice = $this->input('type') === OfferType::Price->value;
        $product = ['nullable', 'integer', Rule::exists('inventory_products', 'id')->withoutTrashed()];
        $category = ['nullable', 'integer', Rule::exists('inventory_categories', 'id')->withoutTrashed()];
        $unit = ['nullable', 'integer', Rule::exists('inventory_product_units', 'id')->withoutTrashed()];

        return [
            'name'           => ['required', 'string', 'max:150'],
            'type'           => ['required', Rule::enum(OfferType::class)],
            'discount_type'  => [Rule::requiredIf($isPrice), 'nullable', Rule::enum(DiscountType::class)],
            'discount_value' => [
                Rule::requiredIf($isPrice), 'nullable', 'numeric', 'gt:0', 'max:99999999999',
                Rule::when($this->input('discount_type') === DiscountType::Percentage->value, ['max:100']),
            ],

            'audience'      => ['required', Rule::enum(OfferAudience::class)],
            'segment_ids'   => ['required_if:audience,' . OfferAudience::Segments->value, 'nullable', 'array'],
            'segment_ids.*' => ['integer', 'distinct', Rule::exists('loy_segments', 'id')->withoutTrashed()],
            'code'          => ['nullable', 'string', 'max:50'],

            'starts_at'       => ['required', 'date'],
            'ends_at'         => ['nullable', 'date', 'after:starts_at'],
            'max_per_invoice' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'max_per_member'  => ['nullable', 'integer', 'min:1', 'max:1000000', 'prohibited_if:audience,' . OfferAudience::Everyone->value],
            'max_uses'        => ['nullable', 'integer', 'min:1', 'max:1000000000'],
            'notes'           => ['nullable', 'string', 'max:500'],

            'targets'                   => [Rule::requiredIf($isPrice), 'nullable', 'array', 'max:500'],
            'targets.*'                 => ['array'],
            'targets.*.product_id'      => $product,
            'targets.*.category_id'     => $category,
            'targets.*.product_unit_id' => $unit,

            'buy_items'                   => [Rule::requiredIf(! $isPrice), 'nullable', 'array', 'max:20'],
            'buy_items.*'                 => ['array'],
            'buy_items.*.product_id'      => $product,
            'buy_items.*.category_id'     => $category,
            'buy_items.*.product_unit_id' => $unit,
            'buy_items.*.quantity'        => ['required', 'numeric', 'gt:0', 'max:999999'],

            'gift'                 => [Rule::requiredIf(! $isPrice), 'nullable', 'array'],
            'gift.product_id'      => [Rule::requiredIf(! $isPrice), ...$product],
            'gift.product_unit_id' => $unit,
            'gift.quantity'        => [Rule::requiredIf(! $isPrice), 'nullable', 'numeric', 'gt:0', 'max:999999'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $rows = [];
            foreach (['targets', 'buy_items'] as $key) {
                foreach ((array) $this->input($key, []) as $index => $row) {
                    $rows["{$key}.{$index}"] = $row;
                }
            }
            if (is_array($this->input('gift'))) {
                $rows['gift'] = $this->input('gift');
            }

            $owners = ProductUnit::query()->whereIn('id', array_filter(array_column($rows, 'product_unit_id')))->pluck('product_id', 'id');

            foreach ($rows as $path => $row) {
                if (! empty($row['product_id']) && ! empty($row['category_id'])) {
                    $v->errors()->add("{$path}.category_id", 'اختر صنفاً أو تصنيفاً في السطر الواحد.');
                }
                if (! empty($row['product_unit_id']) && (int) ($owners[$row['product_unit_id']] ?? 0) !== (int) ($row['product_id'] ?? 0)) {
                    $v->errors()->add("{$path}.product_unit_id", 'الوحدة المختارة لا تخص هذا الصنف.');
                }
            }
        });
    }

    public function attributes(): array
    {
        return [
            'name'                 => 'اسم العرض',
            'type'                 => 'نوع العرض',
            'discount_type'        => 'نوع التخفيض',
            'discount_value'       => 'قيمة التخفيض',
            'audience'             => 'لمن العرض',
            'segment_ids'          => 'الشرائح',
            'code'                 => 'كود العرض',
            'starts_at'            => 'بداية العرض',
            'ends_at'              => 'نهاية العرض',
            'max_per_invoice'      => 'أقصى هدايا في الفاتورة',
            'max_per_member'       => 'أقصى فواتير للعضو',
            'max_uses'             => 'أقصى فواتير للعرض',
            'targets'              => 'الأصناف المشمولة',
            'buy_items'            => 'أصناف الشراء',
            'buy_items.*.quantity' => 'الكمية',
            'gift'                 => 'الهدية',
            'gift.product_id'      => 'صنف الهدية',
            'gift.quantity'        => 'كمية الهدية',
        ];
    }
}
