<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Services;

use App\Models\User;
use App\Modules\Clinic\Enums\CardFieldType;
use App\Modules\Clinic\Enums\MedicalTermCategory;
use App\Modules\Clinic\Models\MedicalTerm;
use App\Modules\Clinic\Models\Specialty;
use App\Modules\Clinic\Models\SpecialtyField;
use App\Modules\Clinic\Models\Visit;
use App\Modules\Clinic\Support\MedicalText;
use App\Modules\Clinic\Support\SpecialtyCardTemplates;
use Illuminate\Support\Facades\DB;

/** كرت التخصص: أسئلته وقوائم خياراته. */
class SpecialtyCardService
{
    /** يضيف القالب إلى كرت التخصص دون تكرار أو مسح ما أُضيف يدوياً. */
    public function applyTemplate(Specialty $specialty, string $key): void
    {
        $template = SpecialtyCardTemplates::all()[$key];

        DB::transaction(function () use ($specialty, $template): void {
            Specialty::whereKey($specialty->id)->lockForUpdate()->first();
            $order = (int) $specialty->fields()->max('sort_order');

            foreach ($template['fields'] as $definition) {
                $field = $specialty->fields()->withTrashed()->firstOrNew(['label' => $definition['label']]);

                if (! $field->exists) {
                    $field->fill(['sort_order' => ++$order] + collect($definition)->except('terms')->all())->save();
                } elseif ($field->trashed()) {
                    $field->restore();
                }

                $this->addMissingTerms(MedicalTermCategory::FIELD, $definition['terms'] ?? [], $specialty->id, $field->id);
            }

            $this->addMissingTerms(MedicalTermCategory::COMPLAINT, $template['complaint'], $specialty->id);
            $this->addMissingTerms(MedicalTermCategory::DIAGNOSIS, $template['diagnosis'], $specialty->id);
        });
    }

    /** الأمراض المزمنة والحساسية. ما حذفه المدير من قبل لا يعود. */
    public function seedGeneralTerms(): void
    {
        DB::transaction(function (): void {
            foreach (SpecialtyCardTemplates::general() as $category => $terms) {
                $this->addMissingTerms(MedicalTermCategory::from($category), $terms, null);
            }
        });
    }

    /** يعيد الخيار الموجود إن كُتب من قبل بشكل آخر («ازمة» و«أزمة»)، حتى لا تتكرر القائمة. */
    public function addTerm(array $data, User $actor): MedicalTerm
    {
        $category = MedicalTermCategory::from($data['category']);
        $fieldId = isset($data['specialty_field_id']) ? (int) $data['specialty_field_id'] : null;
        $specialtyId = match (true) {
            $category->isGeneral() => null,
            $fieldId !== null      => (int) SpecialtyField::findOrFail($fieldId)->specialty_id,
            default                => (int) $data['specialty_id'],
        };

        return DB::transaction(function () use ($data, $actor, $category, $specialtyId, $fieldId): MedicalTerm {
            $name = MedicalText::normalize($data['name']);
            $existing = MedicalTerm::inList($category, $specialtyId, $fieldId)
                ->lockForUpdate()
                ->get()
                ->first(fn (MedicalTerm $term): bool => MedicalText::normalize($term->name) === $name);

            return $existing ?? MedicalTerm::create([
                'category'           => $category,
                'specialty_id'       => $specialtyId,
                'specialty_field_id' => $fieldId,
                'name'               => $data['name'],
                'keywords'           => $data['keywords'] ?? null,
                'has_side'           => (bool) ($data['has_side'] ?? false),
                'created_by_user_id' => $actor->id,
            ])->fresh();
        });
    }

    /** عند انتهاء الزيارة: ما اختير فيها يتقدم في القوائم. */
    public function countUsage(Visit $visit): void
    {
        $visit->loadMissing(['doctor:id,specialty_id', 'answers.field']);
        $specialtyId = $visit->doctor?->specialty_id;

        if ($specialtyId === null) {
            return;
        }

        foreach ([
            [MedicalTermCategory::COMPLAINT, $visit->chief_complaint],
            [MedicalTermCategory::DIAGNOSIS, $visit->diagnosis],
        ] as [$category, $text]) {
            $this->incrementUsage($category, $text, (int) $specialtyId);
        }

        foreach ($visit->answers as $answer) {
            if ($answer->field?->type === CardFieldType::CHOICE) {
                $this->incrementUsage(MedicalTermCategory::FIELD, (string) $answer->value, (int) $answer->field->specialty_id, $answer->specialty_field_id);
            }
        }
    }

    private function incrementUsage(MedicalTermCategory $category, ?string $text, int $specialtyId, ?int $fieldId = null): void
    {
        $names = MedicalText::termNames($text);

        if ($names !== []) {
            MedicalTerm::inList($category, $specialtyId, $fieldId)->whereIn('name', $names)->increment('usage_count');
        }
    }

    /** @param array<int, array{0: string, 1: string, 2: bool}> $terms */
    private function addMissingTerms(MedicalTermCategory $category, array $terms, ?int $specialtyId, ?int $fieldId = null): void
    {
        $known = MedicalTerm::withTrashed()->inList($category, $specialtyId, $fieldId)->pluck('name')
            ->map(fn (string $name): string => MedicalText::normalize($name))
            ->flip();

        foreach ($terms as [$name, $keywords, $hasSide]) {
            if (! $known->has(MedicalText::normalize($name))) {
                MedicalTerm::create([
                    'category' => $category, 'specialty_id' => $specialtyId, 'specialty_field_id' => $fieldId,
                    'name' => $name, 'keywords' => $keywords, 'has_side' => $hasSide,
                ]);
            }
        }
    }
}
