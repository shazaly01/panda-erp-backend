<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * إجراءات على الأعضاء: التسجيل بالجملة، والنقل، وتسوية النقاط. لكل مسار حقوله
 */
class MemberActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $segment = ['required', 'integer', Rule::exists('loy_segments', 'id')->where('is_active', true)->withoutTrashed()];
        $reason = ['required', 'string', 'min:3', 'max:500'];

        return match ($this->route()->getActionMethod()) {
            'bulk'     => [
                'partner_ids'   => ['required', 'array', 'min:1', 'max:500'],
                'partner_ids.*' => ['integer', 'distinct', Rule::exists('partners', 'id')->withoutTrashed()],
                'segment_id'    => $segment,
            ],
            'transfer' => ['segment_id' => $segment, 'reason' => $reason],
            'adjust'   => ['points' => ['required', 'numeric', 'not_in:0', 'between:-99999999,99999999'], 'reason' => $reason],
            'update'   => ['is_active' => ['required', 'boolean']],
        };
    }

    public function attributes(): array
    {
        return ['partner_ids' => 'العملاء', 'segment_id' => 'الشريحة', 'reason' => 'السبب', 'points' => 'النقاط', 'is_active' => 'الحالة'];
    }
}
