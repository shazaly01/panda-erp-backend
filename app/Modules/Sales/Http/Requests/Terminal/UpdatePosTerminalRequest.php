<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests\Terminal;

use App\Modules\Sales\Models\PosTerminal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePosTerminalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $terminal = $this->route('posTerminal');
        $terminalId = is_object($terminal) ? $terminal->id : $terminal;

        return [
            'code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('pos_terminals', 'code')
                    ->ignore($terminalId)
                    ->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'branch_id' => ['nullable', 'integer'],
            'warehouse_id' => ['sometimes', 'required', 'integer', 'exists:inventory_warehouses,id'],
            'bom_warehouse_id' => ['nullable', 'integer', 'exists:inventory_warehouses,id'],
            'cost_center_id' => [
                'nullable',
                'integer',
                Rule::exists('cost_centers', 'id')->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
            'price_list_id' => ['nullable', 'integer', 'exists:inventory_price_lists,id'],
            'box_id' => [
                'nullable',
                'integer',
                Rule::exists('boxes', 'id')->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
            'bank_account_id' => [
                'nullable',
                'integer',
                Rule::exists('bank_accounts', 'id')->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
            'default_partner_id' => [
                'nullable',
                'integer',
                Rule::exists('partners', 'id')->where(
                    fn ($q) => $q->where('is_customer', true)->whereNull('deleted_at')
                ),
            ],
            'ui_mode' => ['sometimes', 'string', Rule::in(PosTerminal::UI_MODES)],
            'allowed_category_ids' => ['nullable', 'array'],
            'allowed_category_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('inventory_categories', 'id')->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
            'allowed_user_ids' => ['nullable', 'array'],
            'allowed_user_ids.*' => ['integer', 'distinct', 'exists:users,id'],
            'settings' => ['nullable', 'array'],
            'settings.enable_order_types' => ['sometimes', 'boolean'],
            'settings.enable_tables' => ['sometimes', 'boolean'],
            'settings.enable_service_charge' => ['sometimes', 'boolean'],
            'settings.enable_delivery_fee' => ['sometimes', 'boolean'],
            'settings.enable_quick_items' => ['sometimes', 'boolean'],
            'settings.auto_print_receipt' => ['sometimes', 'boolean'],
            'settings.stock_enforcement_mode' => ['sometimes', 'string', Rule::in(PosTerminal::STOCK_ENFORCEMENT_MODES)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.unique' => 'رمز نقطة البيع مستخدم من قبل.',
            'name.required' => 'اسم نقطة البيع مطلوب.',
            'warehouse_id.required' => 'يجب تحديد المستودع المرتبط بنقطة البيع.',
            'warehouse_id.exists' => 'المستودع المحدد غير موجود بالنظام.',
            'bom_warehouse_id.exists' => 'مستودع المواد الأولية المحدد غير موجود بالنظام.',
            'settings.stock_enforcement_mode.in' => 'سياسة الرقابة المخزنية المحددة غير صالحة.',
            'cost_center_id.exists' => 'مركز التكلفة المحدد غير موجود بالنظام.',
            'price_list_id.exists' => 'قائمة الأسعار المحددة غير موجودة بالنظام.',
            'box_id.exists' => 'الصندوق النقدي المحدد غير موجود بالنظام.',
            'bank_account_id.exists' => 'الحساب البنكي المحدد غير موجود بالنظام.',
            'default_partner_id.exists' => 'العميل الافتراضي المحدد غير موجود أو غير مصنف كعميل.',
            'ui_mode.in' => 'قالب تشغيل الكاشير غير صالح.',
            'allowed_category_ids.*.exists' => 'أحد التصنيفات المحددة غير موجود بالنظام.',
            'allowed_user_ids.*.exists' => 'أحد المستخدمين المحددين غير موجود بالنظام.',
        ];
    }
}