<?php

declare(strict_types=1);

namespace App\Modules\Studies\Services;

use App\Modules\Studies\Enums\ItemSection;
use App\Modules\Studies\Enums\PriceStatus;

/**
 * الدراسة نصاً جاهزاً للنشر في واتساب، وفيها تاريخ الأسعار لأن المنشور يبقى متداولاً بعد تغيرها
 */
class StudyShareText
{
    /**
     * @param array<string, mixed> $study
     * @param array<string, mixed> $size
     */
    public function build(array $study, array $size, ?string $appUrl): string
    {
        $parts = [
            "*دراسة جدوى: {$study['name']}*\n{$size['name']} - {$study['region']['name']}\nالأسعار بتاريخ " . $this->date($study['prices_as_of']),
            $this->summary($study, $size),
            $this->lines('تكاليف التأسيس (مرة واحدة)', $size, ItemSection::Setup),
            $this->lines("تكاليف التشغيل (كل {$study['cycle_name']})", $size, ItemSection::Running),
            $this->lines('البيع المتوقع قبل الفاقد', $size, ItemSection::Output),
            "*الاحتمالات (كل {$study['cycle_name']})*\n" . implode("\n", array_map(
                fn (array $s): string => "- {$s['label']}: " . ($s['profit'] >= 0 ? 'ربح ' : 'خسارة ') . $this->money(abs($s['profit'])) . ($s['note'] ? " ({$s['note']})" : ''),
                $size['scenarios']
            )),
            "*المخاطر وكيف تتفاداها*\n" . implode("\n", array_map(fn (array $r): string => "- {$r['title']}: {$r['prevention']}", $study['risks'])),
            "*الخطوات*\n" . implode("\n", array_map(
                fn (array $step, int $i): string => ($i + 1) . ". {$step['title']} (من يوم {$step['start_day']}، المدة {$step['duration_days']} يوم)",
                $study['steps'],
                array_keys($study['steps'])
            )),
            $study['disclaimer'],
            'فكرتك؟ سودنها.',
            $appUrl ? "الأسعار المحدثة والخطة ومشاريع أكثر في تطبيق سودنة:\n{$appUrl}" : null,
        ];

        return implode("\n\n", array_filter($parts));
    }

    /**
     * @param array<string, mixed> $study
     * @param array<string, mixed> $size
     */
    protected function summary(array $study, array $size): string
    {
        $profit = $size['profit'] >= 0 ? 'الربح المتوقع' : 'الخسارة المتوقعة';

        return implode("\n", array_filter([
            'محتاج: ' . $this->money($size['capital']),
            "{$profit} كل {$study['cycle_name']} ({$study['cycle_days']} يوم): " . $this->money(abs($size['profit'])),
            'ممكن تخسر: ' . $this->money($size['max_loss']),
            $size['payback_days'] !== null ? "ترجع تكلفة التأسيس بعد: {$size['payback_days']} يوم تقريباً" : null,
        ]));
    }

    /**
     * @param array<string, mixed> $size
     */
    protected function lines(string $title, array $size, ItemSection $section): ?string
    {
        $lines = array_filter($size['lines'], fn (array $line): bool => $line['section'] === $section->value);
        if ($lines === []) {
            return null;
        }

        return "*{$title}*\n" . implode("\n", array_map(function (array $line): string {
            $tags = array_filter([
                $line['status'] !== PriceStatus::Confirmed->value ? $line['status_label'] : null,
                $line['is_old'] ? 'سعر قديم' : null,
            ]);

            return "- {$line['name']}: " . $this->quantity($line['quantity']) . " {$line['unit']} × " . $this->money($line['price'])
                . ' = ' . $this->money($line['total']) . ($tags !== [] ? ' [' . implode('، ', $tags) . ']' : '');
        }, $lines));
    }

    protected function money(float $amount): string
    {
        return $this->quantity($amount, 2) . ' جنيه';
    }

    /** دون أصفار بعد الفاصلة */
    protected function quantity(float $value, int $decimals = 3): string
    {
        $text = number_format($value, $decimals);

        return rtrim(rtrim($text, '0'), '.');
    }

    protected function date(string $date): string
    {
        return implode('/', array_map('intval', array_reverse(explode('-', $date))));
    }
}
