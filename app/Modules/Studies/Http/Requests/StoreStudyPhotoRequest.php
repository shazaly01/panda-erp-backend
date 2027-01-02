<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreStudyPhotoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // الحد صغير لأن الصورة تُفتح على شبكات ضعيفة
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:1024', 'dimensions:min_width=600,min_height=300,max_width=3000,max_height=3000'],
        ];
    }

    public function messages(): array
    {
        return [
            'photo.required'   => 'اختر صورة الدراسة.',
            'photo.mimes'      => 'الصورة يجب أن تكون بصيغة JPG أو PNG أو WebP.',
            'photo.max'        => 'حجم الصورة يجب ألا يتجاوز 1 ميجابايت حتى تفتح على الشبكة الضعيفة.',
            'photo.dimensions' => 'عرض الصورة بين 600 و3000 بكسل، وارتفاعها بين 300 و3000.',
            'photo.uploaded'   => 'تعذّر رفع الصورة. تأكد من أن حجمها لا يتجاوز 1 ميجابايت.',
        ];
    }
}
