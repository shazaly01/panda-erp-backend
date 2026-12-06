<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Requests\Categories;

use App\Modules\Inventory\Models\Category;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCategoryRequest extends FormRequest
{
    /**
     * تحديد ما إذا كان المستخدم مصرحاً له بتنفيذ هذا الطلب
     */
    public function authorize(): bool
    {
        return $this->user()->can('create', Category::class);
    }

    /**
     * تطبيع القيم القادمة عبر multipart/form-data عند إرفاق صورة مع التصنيف
     */
    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach (['code', 'parent_id', 'description'] as $nullableField) {
            if ($this->has($nullableField) && $this->input($nullableField) === '') {
                $normalized[$nullableField] = null;
            }
        }

        if ($this->has('is_active') && is_string($this->input('is_active'))) {
            $boolVal = filter_var($this->input('is_active'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($boolVal !== null) {
                $normalized['is_active'] = $boolVal;
            }
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    /**
     * قواعد التحقق الخاصة بإنشاء تصنيف جديد
     */
    public function rules(): array
    {
        return [
            'code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('inventory_categories', 'code')->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
            'name' => ['required', 'string', 'max:255'],
            'parent_id' => [
                'nullable',
                'integer',
                Rule::exists('inventory_categories', 'id')->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
            'description' => ['nullable', 'string', 'max:1000'],
            'image' => ['nullable', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:1024'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * مصفوفة الرسائل المخصصة للتحقق
     */
    public function messages(): array
    {
        return [
            'code.unique' => 'رمز التصنيف مستخدم من قبل.',
            'name.required' => 'اسم التصنيف مطلوب.',
            'parent_id.exists' => 'التصنيف الأب المحدد غير موجود.',
            'image.image' => 'الملف المرفوع يجب أن يكون صورة صالحة.',
            'image.mimes' => 'صيغة الصورة غير مدعومة. الصيغ المسموحة: JPG, PNG, WEBP.',
            'image.max' => 'حجم صورة التصنيف يجب ألا يتجاوز 1 ميجابايت.',
        ];
    }
}