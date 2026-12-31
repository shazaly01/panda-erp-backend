<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Services\Pricing;

/**
 * إجماليات سلة قبل حفظها، بنفس تقريب SalesInvoiceService::calculateInvoiceFinancials
 * حتى يطابق ما يراه الكاشير ما تُحفظ به الفاتورة
 */
class InvoiceMath
{
    /**
     * @param array<string, mixed> $data بيانات فاتورة: items والخصم العام والخدمة والتوصيل
     * @return array{lines: float, tax: float, net: float, total: float} net: صافي البضاعة بعد كل الخصومات
     */
    public static function totals(array $data): array
    {
        $lines = 0.0;
        $tax = 0.0;

        foreach ($data['items'] as $item) {
            $net = round(self::gross($item) - self::discount($item), 2);
            $lines += $net;
            $tax += round($net * ((float) ($item['tax_rate'] ?? 0) / 100), 2);
        }

        $value = (float) ($data['discount_value'] ?? 0);
        $discount = ($data['discount_type'] ?? 'fixed') === 'percentage'
            ? round($lines * ($value / 100), 2)
            : min($lines, round($value, 2));
        $net = round($lines - $discount, 2);

        return [
            'lines' => round($lines, 2),
            'tax'   => round($tax, 2),
            'net'   => $net,
            'total' => max(0.0, round($net + $tax + (float) ($data['service_charge'] ?? 0) + (float) ($data['delivery_fee'] ?? 0), 2)),
        ];
    }

    /**
     * @param array<string, mixed> $item
     */
    public static function gross(array $item): float
    {
        return round((float) $item['quantity'] * (float) $item['unit_price'], 2);
    }

    /**
     * @param array<string, mixed> $item
     */
    public static function discount(array $item): float
    {
        $value = (float) ($item['discount_value'] ?? 0);

        return ($item['discount_type'] ?? 'fixed') === 'percentage'
            ? round(self::gross($item) * ($value / 100), 2)
            : min(self::gross($item), round($value, 2));
    }
}
