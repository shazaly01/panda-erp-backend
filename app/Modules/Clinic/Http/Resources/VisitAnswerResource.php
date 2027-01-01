<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Resources;

use App\Modules\Clinic\Enums\CardFieldType;
use App\Modules\Clinic\Enums\PregnancyStatus;
use App\Modules\Clinic\Support\PregnancyCalculator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VisitAnswerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'field_id'      => $this->specialty_field_id,
            'specialty_id'  => $this->field->specialty_id,
            'label'         => $this->field->label,
            'english_label' => $this->field->english_label,
            'type'          => $this->field->type->value,
            'filled_by'     => $this->field->filled_by->value,
            'sort_order'    => $this->field->sort_order,
            'value'         => $this->value,
            'pregnancy'     => $this->when($this->field->type === CardFieldType::PREGNANCY, fn (): ?array => $this->pregnancy()),
        ];
    }

    /** عمر الحمل في يوم الزيارة نفسها، فتبقى الزيارات القديمة صحيحة. */
    private function pregnancy(): ?array
    {
        $isPregnant = ($this->value['status'] ?? null) === PregnancyStatus::PREGNANT->value;
        $visitDate = $this->visit?->visit_date;

        return $isPregnant && filled($this->value['lmp'] ?? null) && $visitDate !== null
            ? PregnancyCalculator::describe($this->value['lmp'], $visitDate)
            : null;
    }
}
