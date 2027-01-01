<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Services;

use App\Models\User;
use App\Modules\Clinic\Enums\CardFieldType;
use App\Modules\Clinic\Enums\PregnancyStatus;
use App\Modules\Clinic\Models\SpecialtyField;
use App\Modules\Clinic\Models\Visit;
use Illuminate\Validation\ValidationException;

/** يحفظ إجابات كرت الزيارة. ما لم يُرسل يبقى كما هو، فلا يمسح الطبيب والاستقبال إجابات بعضهما. */
class VisitAnswerService
{
    /** @param array<int, array{field_id: int, value: mixed}> $answers */
    public function save(Visit $visit, array $answers, ?User $actor): void
    {
        if ($answers === []) {
            return;
        }

        $visit->loadMissing('doctor:id,specialty_id');
        $fields = SpecialtyField::withTrashed()
            ->whereKey(array_column($answers, 'field_id'))
            ->where(fn ($query) => $query
                ->where('specialty_id', $visit->doctor?->specialty_id)
                // موعد نُقل إلى طبيب تخصص آخر: تبقى إجاباته السابقة قابلة للتصحيح
                ->orWhereIn('id', $visit->answers()->select('specialty_field_id')))
            ->get()
            ->keyBy('id');

        foreach ($answers as $answer) {
            $field = $fields->get((int) $answer['field_id'])
                ?? $this->fail('السؤال المرسل ليس من كرت هذا التخصص. حدّث الصفحة ثم أعد المحاولة.');
            $value = $this->clean($field, $answer['value'] ?? null);

            if ($value === null) {
                $visit->answers()->where('specialty_field_id', $field->id)->delete();
            } else {
                $visit->answers()->updateOrCreate(
                    ['specialty_field_id' => $field->id],
                    ['value' => $value, 'updated_by_user_id' => $actor?->id]
                );
            }
        }

        // تعتمد عليه الشاشات لمعرفة أي نسخة أحدث
        $visit->touch();
        $visit->unsetRelation('answers');
    }

    private function clean(SpecialtyField $field, mixed $value): string|array|null
    {
        if ($field->type === CardFieldType::PREGNANCY) {
            return $this->cleanPregnancy($field, $value);
        }

        if ($value !== null && ! is_scalar($value)) {
            $this->fail("قيمة «{$field->label}» غير صحيحة.");
        }

        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        if ($field->type === CardFieldType::DATE && ! $this->isPastDate($text)) {
            $this->fail("«{$field->label}»: أدخل سنة، أو سنة وشهراً، أو تاريخاً كاملاً ليس في المستقبل.");
        }

        if (mb_strlen($text) > 1000) {
            $this->fail("«{$field->label}» أطول من المسموح.");
        }

        return $text;
    }

    private function cleanPregnancy(SpecialtyField $field, mixed $value): ?array
    {
        if ($value === null || $value === []) {
            return null;
        }

        $status = is_array($value) && is_string($value['status'] ?? null) ? PregnancyStatus::tryFrom($value['status']) : null;
        $lastPeriod = is_array($value) ? ($value['lmp'] ?? null) : null;

        if (! is_array($value) || (filled($value['status'] ?? null) && $status === null)) {
            $this->fail("قيمة «{$field->label}» غير صحيحة.");
        }

        if (filled($lastPeriod) && (! is_string($lastPeriod) || strlen($lastPeriod) !== 10 || ! $this->isPastDate($lastPeriod))) {
            $this->fail('تاريخ آخر دورة يجب أن يكون يوماً كاملاً ليس في المستقبل.');
        }

        if ($status === null && blank($lastPeriod)) {
            return null;
        }

        return [
            'status'         => $status?->value,
            'lmp'            => filled($lastPeriod) ? $lastPeriod : null,
            'is_approximate' => filled($lastPeriod) && (bool) ($value['is_approximate'] ?? false),
        ];
    }

    /** «1990» أو «2025-10» أو «2025-10-03» */
    private function isPastDate(string $text): bool
    {
        if (preg_match('/^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?$/', $text, $parts) !== 1) {
            return false;
        }

        return (int) $parts[1] >= 1900
            && checkdate((int) ($parts[2] ?? 1), (int) ($parts[3] ?? 1), (int) $parts[1])
            && $text <= substr(today()->toDateString(), 0, strlen($text));
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['answers' => [$message]]);
    }
}
