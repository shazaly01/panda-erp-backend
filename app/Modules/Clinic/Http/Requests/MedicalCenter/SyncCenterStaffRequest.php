<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Requests\MedicalCenter;

use App\Modules\Clinic\Enums\CenterStaffRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SyncCenterStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'staff'              => ['present', 'array'],
            'staff.*.user_id'    => [
                'required',
                'integer',
                'distinct',
                Rule::exists('users', 'id')->whereNull('deleted_at'),
            ],
            'staff.*.staff_role' => ['required', Rule::enum(CenterStaffRole::class)],
            'staff.*.is_active'  => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'staff.present'               => 'قائمة طاقم المركز مطلوبة.',
            'staff.array'                 => 'صيغة بيانات طاقم المركز غير صحيحة.',
            'staff.*.user_id.required'    => 'معرف المستخدم مطلوب لكل عنصر في الطاقم.',
            'staff.*.user_id.distinct'    => 'لا يمكن تكرار نفس الموظف أكثر من مرة في طاقم المركز.',
            'staff.*.user_id.exists'      => 'أحد المستخدمين المحددين غير موجود.',
            'staff.*.staff_role.required' => 'دور الموظف داخل المركز مطلوب.',
            'staff.*.staff_role.enum'     => 'دور الموظف داخل المركز غير صالح.',
        ];
    }
}