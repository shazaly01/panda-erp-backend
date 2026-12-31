<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests\Table;

use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Sales\Models\PosShift;
use App\Modules\Sales\Models\PosTable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AssignTableOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'shift_id' => ['required', 'integer', 'exists:pos_shifts,id'],
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'customer_name_text' => ['nullable', 'string', 'max:255'],
            'discount_type' => ['nullable', 'string', 'in:fixed,percentage'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'service_charge' => ['nullable', 'numeric', 'min:0'],
            'delivery_fee' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:inventory_products,id'],
            'items.*.unit_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_type' => ['nullable', 'string', 'in:fixed,percentage'],
            'items.*.discount_value' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0'],
            'items.*.options' => ['nullable', 'array'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'items.*.loyalty_offer_id' => ['nullable', 'integer'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->validateShiftAndTable($validator);
            $this->validateItemsMinimumPrices($validator);
        });
    }

    protected function validateShiftAndTable(Validator $validator): void
    {
        $table = $this->route('posTable');
        if ($table instanceof PosTable && ! $table->is_active) {
            $validator->errors()->add('pos_table_id', 'هذه الطاولة معطّلة حالياً ولا يمكن تسجيل طلبات عليها.');
        }

        if ($validator->errors()->has('shift_id') || ! $this->filled('shift_id')) {
            return;
        }

        $shift = PosShift::find((int) $this->input('shift_id'));
        if (! $shift || $shift->status !== 'open') {
            $validator->errors()->add('shift_id', 'لا يمكن تسجيل طلب على وردية مغلقة.');
            return;
        }

        if (
            $table instanceof PosTable
            && $shift->pos_terminal_id !== null
            && (int) $shift->pos_terminal_id !== (int) $table->pos_terminal_id
        ) {
            $validator->errors()->add('shift_id', 'هذه الطاولة لا تتبع لنقطة البيع الخاصة بالوردية الحالية.');
        }
    }

    protected function validateItemsMinimumPrices(Validator $validator): void
    {
        $items = $this->input('items', []);
        if (! is_array($items) || empty($items)) {
            return;
        }

        foreach ($items as $index => $item) {
            $productId = isset($item['product_id']) ? (int) $item['product_id'] : 0;
            $unitId = isset($item['unit_id']) && $item['unit_id'] !== null ? (int) $item['unit_id'] : null;
            $unitPrice = isset($item['unit_price']) && is_numeric($item['unit_price']) ? (float) $item['unit_price'] : null;

            if ($productId <= 0 || $unitPrice === null) {
                continue;
            }

            $productUnit = null;
            if ($unitId) {
                $productUnit = ProductUnit::with(['product', 'unit'])
                    ->where('product_id', $productId)
                    ->where(function ($q) use ($unitId): void {
                        $q->where('id', $unitId)->orWhere('unit_id', $unitId);
                    })
                    ->first();
            }

            if (! $productUnit) {
                $productUnit = ProductUnit::with(['product', 'unit'])
                    ->where('product_id', $productId)
                    ->first();
            }

            if ($productUnit) {
                $minAllowedPrice = (float) $productUnit->min_allowed_price;
                if ($minAllowedPrice > 0 && $unitPrice < $minAllowedPrice) {
                    $productName = $productUnit->product?->name ?? "رقم {$productId}";
                    $unitName = $productUnit->unit?->name ?? 'المحددة';
                    $validator->errors()->add(
                        "items.{$index}.unit_price",
                        "سعر الصنف [{$productName}] لوحدة [{$unitName}] ({$unitPrice}) أقل من السعر الأدنى المسموح به ({$minAllowedPrice})."
                    );
                }
            }
        }
    }

    public function messages(): array
    {
        return [
            'shift_id.required' => 'الوردية النشطة مطلوبة لتسجيل طلب الطاولة.',
            'items.required' => 'يجب اختيار صنف واحد على الأقل لتسكينه على الطاولة.',
            'items.min' => 'يجب اختيار صنف واحد على الأقل لتسكينه على الطاولة.',
        ];
    }
}
