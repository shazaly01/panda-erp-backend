<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Requests\Categories;

use App\Modules\Inventory\Models\Category;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateCategoryRequest extends FormRequest
{
    /**
     * تحديد ما إذا كان المستخدم مصرحاً له بتنفيذ هذا الطلب
     */
    public function authorize(): bool
    {
        $category = $this->route('category');

        return $category && ($this->user()->can('update', $category) ?? false);
    }

    /**
     * تطبيع القيم القادمة عبر multipart/form-data عند تحديث صورة التصنيف
     */
    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach (['code', 'parent_id', 'description'] as $nullableField) {
            if ($this->has($nullableField) && $this->input($nullableField) === '') {
                $normalized[$nullableField] = null;
            }
        }

        foreach (['is_active', 'remove_image'] as $boolField) {
            if ($this->has($boolField) && is_string($this->input($boolField))) {
                $boolVal = filter_var($this->input($boolField), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($boolVal !== null) {
                    $normalized[$boolField] = $boolVal;
                }
            }
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    /**
     * قواعد التحقق الخاصة بتحديث التصنيف
     */
    public function rules(): array
    {
        $category = $this->route('category');
        $categoryId = is_object($category) ? $category->id : $category;

        return [
            'code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('inventory_categories', 'code')
                    ->ignore($categoryId)
                    ->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'parent_id' => [
                'nullable',
                'integer',
                Rule::exists('inventory_categories', 'id')->where(fn ($q) => $q->whereNull('deleted_at')),
            ],
            'description' => ['nullable', 'string', 'max:1000'],
            'image' => ['nullable', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:1024'],
            'remove_image' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * منع تعيين التصنيف كأب لنفسه أو لأحد تصنيفاته الفرعية لتجنب الحلقة المفرغة في الشجرة
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('parent_id') || ! $this->filled('parent_id')) {
                return;
            }

            $category = $this->route('category');
            $categoryId = is_object($category) ? (int) $category->id : (int) $category;
            $parentId = (int) $this->input('parent_id');

            if ($categoryId <= 0) {
                return;
            }

            if ($parentId === $categoryId) {
                $validator->errors()->add('parent_id', 'لا يمكن تعيين التصنيف كتصنيف أب لنفسه.');

                return;
            }

            $forbiddenParentIds = Category::getDescendantIds([$categoryId]);

            if (in_array($parentId, $forbiddenParentIds, true)) {
                $validator->errors()->add(
                    'parent_id',
                    'لا يمكن نقل التصنيف تحت أحد تصنيفاته الفرعية لتجنب الحلقة المفرغة في الشجرة.'
                );
            }
        });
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
            'remove_image.boolean' => 'حقل إزالة الصورة يجب أن يكون قيمة منطقية.',
        ];
    }
}