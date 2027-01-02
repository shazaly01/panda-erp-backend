<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Requests\App;

use App\Modules\Studies\Models\Region;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegionQueryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'region_id' => ['required', 'integer', Rule::exists('std_regions', 'id')->where('is_active', true)->withoutTrashed()],
        ];
    }

    public function messages(): array
    {
        return [
            'region_id.required' => 'اختر ولايتك.',
            'region_id.exists'   => 'الولاية غير متاحة الآن.',
        ];
    }

    public function region(): Region
    {
        return Region::findOrFail($this->validated('region_id'));
    }
}
