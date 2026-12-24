<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Services;

use App\Modules\Clinic\Support\PhoneNumber;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PatientOtpService
{
    public function __construct(
        private readonly PatientSmsService $smsService
    ) {}

    /**
     * يصدر رمزاً جديداً ويرسله. الاستجابة لا تكشف ما إذا كان الرقم مسجلاً.
     *
     * @return array{expires_in_seconds: int, resend_after_seconds: int, debug_code: string|null}
     */
    public function issue(string $phone): array
    {
        $settings = config('clinic.patient_app.otp');

        $this->guardSendingLimits($phone, $settings);

        $isReview = $this->isReviewPhone($phone);
        $code = $isReview
            ? (string) $settings['review_code']
            : str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $exposeCode = $settings['expose_code'] && app()->isLocal();

        if (! $isReview && ! $exposeCode) {
            $this->sendWithinDailyCap($phone, $code, (int) $settings['daily_cap']);
        }

        Cache::put($this->key('code', $phone), $this->hash($phone, $code), now()->addMinutes($settings['ttl_minutes']));
        RateLimiter::clear($this->key('attempts', $phone));

        return [
            'expires_in_seconds'   => $settings['ttl_minutes'] * 60,
            'resend_after_seconds' => $settings['resend_seconds'],
            'debug_code'           => $exposeCode ? $code : null,
        ];
    }

    /** يتحقق من الرمز ويستهلكه، ويلغيه بعد استنفاد المحاولات. */
    public function verify(string $phone, string $code): void
    {
        $settings = config('clinic.patient_app.otp');
        $codeKey = $this->key('code', $phone);
        $attempts = RateLimiter::hit($this->key('attempts', $phone), $settings['ttl_minutes'] * 60);
        $storedHash = Cache::get($codeKey);

        if ($attempts > $settings['max_attempts']) {
            Cache::forget($codeKey);
            $this->fail('otp', 'تجاوزت عدد المحاولات المسموح، يرجى طلب رمز جديد.');
        }

        if (! is_string($storedHash) || ! hash_equals($storedHash, $this->hash($phone, $code))) {
            $this->fail('otp', 'رمز التحقق غير صحيح أو منتهي الصلاحية.');
        }

        Cache::forget($codeKey);
        RateLimiter::clear($this->key('attempts', $phone));
    }

    private function guardSendingLimits(string $phone, array $settings): void
    {
        $limits = [
            [$this->key('resend', $phone), 1, $settings['resend_seconds']],
            [$this->key('window', $phone), $settings['max_per_phone'], $settings['per_phone_minutes'] * 60],
        ];

        foreach ($limits as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $seconds = RateLimiter::availableIn($key);

                throw new HttpException(429, "يرجى الانتظار {$seconds} ثانية قبل طلب رمز جديد.", null, ['Retry-After' => $seconds]);
            }
        }

        foreach ($limits as [$key, , $decay]) {
            RateLimiter::hit($key, $decay);
        }
    }

    private function sendWithinDailyCap(string $phone, string $code, int $cap): void
    {
        $dailyKey = 'clinic:otp:daily:' . now()->toDateString();

        if (RateLimiter::hit($dailyKey, 86400) > $cap) {
            Log::critical('[Clinic OTP] تم بلوغ السقف اليومي لرسائل التحقق.', ['cap' => $cap]);

            throw new HttpException(503, 'تعذّر إرسال رمز التحقق حالياً، يرجى المحاولة لاحقاً.');
        }

        if (! $this->smsService->send($phone, "رمز التحقق الخاص بك في العيادات هو: {$code}")) {
            // فشل المزود ليس ذنب المريض: نسمح له بإعادة المحاولة فوراً
            RateLimiter::clear($this->key('resend', $phone));

            throw new HttpException(503, 'تعذّر إرسال رمز التحقق حالياً، يرجى المحاولة لاحقاً.');
        }
    }

    private function isReviewPhone(string $phone): bool
    {
        $settings = config('clinic.patient_app.otp');

        return ! empty($settings['review_phone'])
            && preg_match('/^\d{6}$/', (string) $settings['review_code']) === 1
            && PhoneNumber::normalize((string) $settings['review_phone']) === $phone;
    }

    private function hash(string $phone, string $code): string
    {
        return hash_hmac('sha256', $phone . '|' . $code, (string) config('app.key'));
    }

    private function key(string $type, string $phone): string
    {
        return "clinic:otp:{$type}:" . md5($phone);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
