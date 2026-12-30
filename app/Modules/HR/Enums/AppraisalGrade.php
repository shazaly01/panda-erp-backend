<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

/**
 * التقديرات الخمسة التي يختار منها المقيّم، ونسبة كل تقدير من وزن الجزء
 */
enum AppraisalGrade: string
{
    case Excellent = 'excellent';
    case VeryGood = 'very_good';
    case Good = 'good';
    case Fair = 'fair';
    case Weak = 'weak';

    public function label(): string
    {
        return match ($this) {
            self::Excellent => 'ممتاز',
            self::VeryGood => 'جيد جداً',
            self::Good => 'جيد',
            self::Fair => 'مقبول',
            self::Weak => 'ضعيف',
        };
    }

    public function percent(): int
    {
        return match ($this) {
            self::Excellent => 100,
            self::VeryGood => 90,
            self::Good => 75,
            self::Fair => 60,
            self::Weak => 40,
        };
    }

    /**
     * التقدير الضعيف وحده يحتاج إلى سبب مكتوب
     */
    public function needsNote(): bool
    {
        return $this === self::Weak;
    }

    /**
     * تقدير المجموع النهائي من 100
     */
    public static function forTotal(float $total): self
    {
        return match (true) {
            $total >= 90 => self::Excellent,
            $total >= 80 => self::VeryGood,
            $total >= 70 => self::Good,
            $total >= 60 => self::Fair,
            default => self::Weak,
        };
    }

    /**
     * @return array<int, array{value: string, label: string, percent: int, needs_note: bool}>
     */
    public static function options(): array
    {
        return array_map(fn (self $grade): array => [
            'value'      => $grade->value,
            'label'      => $grade->label(),
            'percent'    => $grade->percent(),
            'needs_note' => $grade->needsNote(),
        ], self::cases());
    }
}
