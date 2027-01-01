<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Support;

/** الشكوى والتشخيص نص تفصل الفاصلة بين عناصره: «كسر في الساق (يمين)، كدمة». */
final class MedicalText
{
    public const SIDES = ['يمين', 'يسار', 'الجهتان'];

    /** حروف يكتبها الناس بأكثر من شكل: «فاطمه» و«فاطمة»، «اطفال» و«أطفال». */
    public const LETTER_FORMS = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ؤ' => 'و', 'ئ' => 'ي', 'ى' => 'ي', 'ة' => 'ه'];

    /** @return array<int, string> أسماء العناصر دون الجهة */
    public static function termNames(?string $text): array
    {
        $sides = implode('|', self::SIDES);
        $parts = preg_split('/[،,\n]+/u', (string) $text) ?: [];
        $names = array_map(fn (string $part): string => trim((string) preg_replace("/\s*\((?:{$sides})\)\s*$/u", '', trim($part))), $parts);

        return array_values(array_unique(array_filter($names, fn (string $name): bool => $name !== '')));
    }

    public static function normalize(string $text): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim(strtr($text, self::LETTER_FORMS))));
    }
}
