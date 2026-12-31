<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Requests;

use App\Modules\Loyalty\Models\Level;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveLevelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'name'       => [$required, 'string', 'max:100', Rule::unique('loy_levels', 'name')->ignore($this->route('level'))->withoutTrashed()],
            'color'      => ['nullable', 'string', 'max:20'],
            'threshold'  => [$required, 'numeric', 'min:0', 'max:9999999999999'],
            'multiplier' => [$required, 'numeric', 'min:0', 'max:100'],
            'is_active'  => ['sometimes', 'boolean'],
        ];
    }

    /**
     * مستويان مفعّلان بحد واحد لا يُعرف أيهما يناله العضو
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $level = $this->route('level');
            $isActive = $this->has('is_active') ? $this->boolean('is_active') : ($level?->is_active ?? true);

            if ($v->errors()->isNotEmpty() || ! $isActive) {
                return;
            }

            $same = Level::query()
                ->where('is_active', true)
                ->where('threshold', $this->input('threshold', $level?->threshold))
                ->when($level, fn ($q) => $q->whereKeyNot($level->id))
                ->first();

            if ($same !== null) {
                $v->errors()->add('threshold', "المستوى ({$same->name}) مفعّل بالحد نفسه. اكتب حداً مختلفاً.");
            }
        });
    }

    public function attributes(): array
    {
        return ['name' => 'اسم المستوى', 'color' => 'اللون', 'threshold' => 'حد الوصول', 'multiplier' => 'مضاعف النقاط'];
    }
}
