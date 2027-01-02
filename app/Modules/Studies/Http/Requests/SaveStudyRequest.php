<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Requests;

use App\Modules\Studies\Enums\ItemSection;
use App\Modules\Studies\Enums\ScenarioType;
use App\Modules\Studies\Enums\StepPhase;
use App\Modules\Studies\Enums\StudyCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * المسودة تُحفظ ناقصة، والنواقص يمنعها StudyReadiness عند النشر
 */
class SaveStudyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'name'             => [$required, 'string', 'max:120'],
            'category'         => ['nullable', Rule::enum(StudyCategory::class)],
            'summary'          => ['nullable', 'string', 'max:300'],
            'description'      => ['nullable', 'string', 'max:5000'],
            'cycle_name'       => ['sometimes', 'required', 'string', 'max:30'],
            'cycle_days'       => ['nullable', 'integer', 'min:1', 'max:730'],
            'setup_days'       => ['sometimes', 'required', 'integer', 'min:0', 'max:730'],
            'reserve_percent'  => ['sometimes', 'required', 'decimal:0,2', 'min:0', 'max:100'],
            'reviewed_by_name' => ['nullable', 'string', 'max:150'],
            'reviewed_at'      => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'sort_order'       => ['sometimes', 'required', 'integer', 'min:0', 'max:999'],

            'region_ids'   => ['sometimes', 'array'],
            'region_ids.*' => ['integer', 'distinct', Rule::exists('std_regions', 'id')->withoutTrashed()],

            // تُرسل معاً لأن البند يشير إلى ترتيب خطوته، وكمياته بترتيب الأحجام
            'sizes'        => ['present_with:steps,items', 'array', 'max:10'],
            'sizes.*.id'   => ['nullable', 'integer'],
            'sizes.*.name' => ['required', 'string', 'max:80'],

            'steps'                 => ['present_with:sizes,items', 'array', 'max:60'],
            'steps.*.title'         => ['required', 'string', 'max:150'],
            'steps.*.details'       => ['nullable', 'string', 'max:3000'],
            'steps.*.phase'         => ['required', Rule::enum(StepPhase::class)],
            'steps.*.start_day'     => ['required', 'integer', 'min:1', 'max:1500'],
            'steps.*.duration_days' => ['required', 'integer', 'min:1', 'max:1500'],

            'items'                   => ['present_with:sizes,steps', 'array', 'max:100'],
            'items.*.item_id'         => ['required', 'integer', Rule::exists('std_items', 'id')->withoutTrashed()],
            'items.*.section'         => ['required', Rule::enum(ItemSection::class)],
            'items.*.step'            => ['nullable', 'integer', 'min:0'],
            'items.*.upfront_percent' => ['nullable', 'decimal:0,2', 'min:0', 'max:100'],
            'items.*.note'            => ['nullable', 'string', 'max:255'],
            'items.*.quantities'      => ['present', 'array'],
            'items.*.quantities.*'    => ['nullable', 'decimal:0,3', 'min:0', 'max:9999999'],

            'scenarios'                       => ['sometimes', 'array', 'max:4'],
            'scenarios.*.type'                => ['required', 'distinct', Rule::enum(ScenarioType::class)],
            'scenarios.*.output_loss_percent' => ['required', 'decimal:0,2', 'min:0', 'max:100'],
            'scenarios.*.sale_price_percent'  => ['required', 'decimal:0,2', 'min:-100', 'max:500'],
            'scenarios.*.cost_percent'        => ['required', 'decimal:0,2', 'min:-100', 'max:500'],
            'scenarios.*.note'                => ['nullable', 'string', 'max:300'],

            'risks'              => ['sometimes', 'array', 'max:30'],
            'risks.*.title'      => ['required', 'string', 'max:150'],
            'risks.*.impact'     => ['required', 'string', 'max:2000'],
            'risks.*.prevention' => ['required', 'string', 'max:2000'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $sizes = count($this->input('sizes', []));
                $steps = count($this->input('steps', []));

                foreach ($this->input('items', []) as $index => $item) {
                    if (count($item['quantities']) !== $sizes || ! array_is_list($item['quantities'])) {
                        $validator->errors()->add("items.{$index}.quantities", 'اكتب خانة كمية لكل حجم.');
                    }
                    if (isset($item['step']) && $item['step'] >= $steps) {
                        $validator->errors()->add("items.{$index}.step", 'الخطوة غير موجودة في الخطة.');
                    }
                }

                // أرقام «المطلوب» والخطة تُحسب بأسعار اليوم، فالمتوقع يطابقها
                foreach ($this->input('scenarios', []) as $index => $scenario) {
                    if ($scenario['type'] === ScenarioType::Expected->value && ((float) $scenario['sale_price_percent'] !== 0.0 || (float) $scenario['cost_percent'] !== 0.0)) {
                        $validator->errors()->add("scenarios.{$index}.type", 'الاحتمال المتوقع بأسعار اليوم نفسها، ويتغير فيه الفاقد فقط.');
                    }
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'               => 'اسم الدراسة مطلوب.',
            'sizes.*.name.required'       => 'اسم الحجم مطلوب.',
            'steps.*.title.required'      => 'عنوان الخطوة مطلوب.',
            'items.*.item_id.required'    => 'اختر البند.',
            'items.*.item_id.exists'      => 'البند غير موجود.',
            'scenarios.*.type.distinct'   => 'الاحتمال مكرر.',
            'risks.*.title.required'      => 'عنوان الخطر مطلوب.',
            'risks.*.impact.required'     => 'اكتب أثر الخطر.',
            'risks.*.prevention.required' => 'اكتب كيف يتفادى الخطر.',
        ];
    }
}
