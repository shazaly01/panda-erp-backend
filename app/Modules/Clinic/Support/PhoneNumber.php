<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Support;

use App\Modules\Core\Support\PhoneNumber as CorePhoneNumber;

/**
 * أرقام حسابات المرضى بمفتاح الدولة المحدد لتطبيق المرضى
 */
class PhoneNumber
{
    /**
     * يوحّد الرقم إلى الصيغة الدولية بدون + أو 00 (مثال: 0912345678 تصبح 249912345678).
     */
    public static function normalize(?string $phone): string
    {
        return CorePhoneNumber::normalize($phone, self::country());
    }

    /** الصيغة المحلية (09...) لأرقام دولة النظام، وغيرها يبقى كما هو. */
    public static function toLocal(string $normalized): string
    {
        return CorePhoneNumber::toLocal($normalized, self::country());
    }

    /** آخر الأرقام المميزة للمشترك، للبحث في أرقام مسجلة بصيغ مختلفة. */
    public static function subscriber(string $normalized): string
    {
        return CorePhoneNumber::subscriber($normalized);
    }

    public static function mask(string $phone): string
    {
        return CorePhoneNumber::mask($phone);
    }

    private static function country(): string
    {
        return (string) config('clinic.patient_app.country_code');
    }
}
