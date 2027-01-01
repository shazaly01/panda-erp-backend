<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\Doctor;

use Illuminate\Foundation\Http\FormRequest;

/** الصورة تُعرض بخلفية شفافة فوق بطاقة الطبيب، فتُقبل الصيغ التي تحمل الشفافية فقط. */
class StoreDoctorPhotoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'photo' => ['required', 'file', 'mimes:png,webp', 'max:2048', 'dimensions:min_width=300,min_height=300,max_width=2000,max_height=2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'photo.required'   => 'اختر صورة الطبيب.',
            'photo.mimes'      => 'الصورة يجب أن تكون بخلفية شفافة بصيغة PNG أو WebP.',
            'photo.max'        => 'حجم الصورة يجب ألا يتجاوز 2 ميجابايت.',
            'photo.dimensions' => 'مقاس الصورة يجب أن يكون بين 300 و2000 بكسل.',
            'photo.uploaded'   => 'تعذّر رفع الصورة. تأكد من أن حجمها لا يتجاوز 2 ميجابايت.',
        ];
    }
}
