<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Support;

class PhoneNumber
{
    private const LOCAL_LENGTH = 9;

    /**
     * يوحّد الرقم إلى الصيغة الدولية بدون + أو 00 (مثال: 0912345678 تصبح 249912345678).
     */
    public static function normalize(?string $phone): string
    {
        $digits = strtr((string) $phone, array_combine(
            ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
        ));
        $digits = (string) preg_replace('/\D+/', '', $digits);

        if (str_starts_with($digits, '00')) {
            return substr($digits, 2);
        }

        $country = (string) config('clinic.patient_app.country_code');

        if (str_starts_with($digits, '0')) {
            return $country . substr($digits, 1);
        }

        return strlen($digits) === self::LOCAL_LENGTH ? $country . $digits : $digits;
    }

    /** الصيغة المحلية (09...) لأرقام دولة النظام، وغيرها يبقى كما هو. */
    public static function toLocal(string $normalized): string
    {
        $country = (string) config('clinic.patient_app.country_code');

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
}
