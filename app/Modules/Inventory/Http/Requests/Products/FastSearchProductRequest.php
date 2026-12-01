<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Requests\Products;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class FastSearchProductRequest extends FormRequest
{
    /**
     * تحديد صلاحية تنفيذ الطلب.
     * يبقى التحقق من صلاحية عرض الأصناف داخل ProductController كما هو.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * توحيد اسم المستودع وتهيئة فلاتر التصنيفات والأعلام المنطقية قبل التحقق.
     *
     * بعض الواجهات الحالية ترسل store_id، بينما ProductController يقرأ
     * warehouse_id. نقبل الاسم القديم كاسم بديل دون تغيير المتحكم أو الواجهات.
     * لا نحذف store_id حتى يمكن التحقق من التعارض عند إرسال الاسمين معاً.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->filled('warehouse_id') && $this->filled('store_id')) {
            $this->merge([
                'warehouse_id' => $this->input('store_id'),
            ]);
        }

        // دعم تمرير category_ids كسلسلة مفصولة بفواصل في طلبات GET (مثال: 1,2,3)
        if ($this->filled('category_ids') && is_string($this->input('category_ids'))) {
            $ids = array_values(array_filter(
                array_map('trim', explode(',', $this->input('category_ids'))),
                static fn (string $value): bool => $value !== ''
            ));

            $this->merge([
                'category_ids' => $ids,
            ]);
        }

        // توحيد القيم النصية "true"/"false" القادمة في رابط الاستعلام لتمر بسلاسة عبر قاعدة boolean
        foreach (['can_be_sold', 'can_be_purchased'] as $flag) {
            if ($this->has($flag) && is_string($this->input($flag))) {
                $normalized = filter_var(
                    $this->input($flag),
                    FILTER_VALIDATE_BOOLEAN,
                    FILTER_NULL_ON_FAILURE
                );

                if ($normalized !== null) {
                    $this->merge([$flag => $normalized]);
                }
            }
        }
    }

    /**
     * قواعد التحقق من مدخلات البحث السريع.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'query' => ['required', 'string', 'max:255'],
            'warehouse_id' => ['nullable', 'integer'],
            'store_id' => ['nullable', 'integer'],
            'price_list_id' => ['nullable', 'integer'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'category_id' => ['nullable', 'integer'],
            'category_ids' => ['nullable', 'array'],
            'category_ids.*' => ['integer'],
            'can_be_sold' => ['nullable', 'boolean'],
            'can_be_purchased' => ['nullable', 'boolean'],
        ];
    }

    /**
     * لا نقبل طلباً يحدد مستودعين مختلفين بالاسمين البديلين.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('warehouse_id') || $validator->errors()->has('store_id')) {
                return;
            }

            if ($this->filled('warehouse_id') && $this->filled('store_id')
                && (int) $this->input('warehouse_id') !== (int) $this->input('store_id')) {
                $validator->errors()->add(
                    'warehouse_id',
                    'معرف المستودع متعارض: يجب أن يشير warehouse_id وstore_id إلى المستودع نفسه.'
                );
            }
        });
    }

    /**
     * الرسائل المخصصة لأخطاء التحقق.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'query.required' => 'حقل البحث أو كود الباركود مطلوب.',
            'query.string' => 'يجب أن يكون نص البحث قيمة نصية صالحة.',
            'warehouse_id.integer' => 'معرف المستودع يجب أن يكون رقماً صحيحاً.',
            'store_id.integer' => 'معرف المستودع المرسل باسم store_id يجب أن يكون رقماً صحيحاً.',
            'price_list_id.integer' => 'معرف قائمة الأسعار يجب أن يكون رقماً صحيحاً.',
            'limit.integer' => 'الحد الأقصى لعدد النتائج يجب أن يكون رقماً صحيحاً.',
            'limit.min' => 'يجب ألا يقل عدد النتائج عن 1.',
            'limit.max' => 'الحد الأقصى لعدد النتائج هو 50 نتيجة.',
            'category_id.integer' => 'معرف التصنيف يجب أن يكون رقماً صحيحاً.',
            'category_ids.array' => 'معرفات التصنيفات يجب أن تكون مصفوفة صالحة.',
            'category_ids.*.integer' => 'كل معرف تصنيف يجب أن يكون رقماً صحيحاً.',
            'can_be_sold.boolean' => 'فلتر إتاحة البيع يجب أن يكون قيمة منطقية.',
            'can_be_purchased.boolean' => 'فلتر إتاحة الشراء يجب أن يكون قيمة منطقية.',
        ];
    }
}