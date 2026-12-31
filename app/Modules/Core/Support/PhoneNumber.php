<?php

declare(strict_types=1);

namespace App\Modules\Core\Support;

/**
 * توحيد أرقام الهواتف إلى الصيغة الدولية بدون + أو 00، ومفتاح الدولة يحدده الموديول المستخدم
 */
class PhoneNumber
{
    public const LOCAL_LENGTH = 9;

    /**
     * مثال بمفتاح 249: الرقم 0912345678 يصبح 249912345678
     */
    public static function normalize(?string $phone, string $country): string
    {
        $digits = strtr((string) $phone, array_combine(
            ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
        ));
        $digits = (string) preg_replace('/\D+/', '', $digits);

        if (str_starts_with($digits, '00')) {
            return substr($digits, 2);
        }

        if (str_starts_with($digits, '0')) {
            return $country . substr($digits, 1);
        }

        return strlen($digits) === self::LOCAL_LENGTH ? $country . $digits : $digits;
    }

    /** الصيغة المحلية (09...) لأرقام دولة النظام، وغيرها يبقى كما هو. */
    public static function toLocal(string $normalized, string $country): string
    {
        return str_starts_with($normalized, $country) ? '0' . substr($normalized, strlen($country)) : $normalized;
    }

    /** آخر الأرقام المميزة للمشترك، للبحث في أرقام مسجلة بصيغ مختلفة. */
    public static function subscriber(string $normalized): string
    {
        return substr($normalized, -self::LOCAL_LENGTH);
    }

    public static function mask(string $phone): string
    {
        return str_repeat('*', max(0, strlen($phone) - 3)) . substr($phone, -3);
    }

    /**
     * رقم واحد كامل: يرفض الناقص، ويرفض خانة كُتب فيها رقمان
     */
    public static function isValid(string $normalized, string $country): bool
    {
        if (str_starts_with($normalized, $country)) {
            return strlen($normalized) === strlen($country) + self::LOCAL_LENGTH;
        }

        return strlen($normalized) >= 10 && strlen($normalized) <= 15;
    }
}
