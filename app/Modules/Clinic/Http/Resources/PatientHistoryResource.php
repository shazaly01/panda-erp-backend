<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Resources;

use App\Modules\Clinic\Models\PatientAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PatientHistoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isPatient = $request->user() instanceof PatientAccount;

        return [
            'patient' => [
                'id'                 => $this->id,
                'file_number'        => $this->file_number,
                'full_name'          => $this->full_name,
                'phone'              => $this->phone,
                'gender'             => $this->gender?->value,
                'gender_label'       => $this->gender?->label(),
                'birth_date'         => $this->birth_date?->toDateString(),
                'birth_date_is_approximate' => (bool) $this->birth_date_is_approximate,
                'age'                => $this->age(),
                'age_in_months'      => $this->ageInMonths(),
                'blood_type'         => $this->blood_type,
                'relation_type'      => $this->relation_type?->value,
                'relation_label'     => $this->relation_type?->label(),
                'medical_alerts'     => $this->medical_alerts,
                'has_medical_alerts' => ! empty($this->medical_alerts),
                'chronic_diseases'   => $this->chronic_diseases,
                'notes'              => $this->when(! $isPatient, $this->notes),
            ],
            'visits'          => VisitResource::collection($this->whenLoaded('visits')),
            'medical_records' => MedicalRecordResource::collection($this->whenLoaded('medicalRecords')),
        ];
    }
}