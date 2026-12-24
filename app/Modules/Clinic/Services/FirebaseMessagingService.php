<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Services;

use App\Modules\Clinic\Models\PatientDevice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * إرسال الإشعارات عبر Firebase Cloud Messaging (HTTP v1) بحساب خدمة.
 */
class FirebaseMessagingService
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public function isConfigured(): bool
    {
        $path = config('clinic.patient_app.notifications.firebase_credentials');

        return is_string($path) && $path !== '' && is_readable($path);
    }

    /** يعيد true عند التسليم لـ Firebase، ويحذف الجهاز الذي أُزيل منه التطبيق. */
    public function send(PatientDevice $device, string $title, string $body, array $data, int $ttlSeconds): bool
    {
        try {
            $credentials = $this->credentials();

            $response = Http::withToken($this->accessToken($credentials))
                ->acceptJson()
                ->timeout(8)
                ->post("https://fcm.googleapis.com/v1/projects/{$credentials['project_id']}/messages:send", [
                    'message' => [
                        'token'        => $device->fcm_token,
                        'notification' => ['title' => $title, 'body' => $body],
                        'data'         => array_map('strval', $data),
                        'android'      => ['priority' => 'HIGH', 'ttl' => $ttlSeconds . 's'],
                        'apns'         => ['headers' => ['apns-expiration' => (string) (time() + $ttlSeconds)], 'payload' => ['aps' => ['sound' => 'default']]],
                    ],
                ]);
        } catch (Throwable $exception) {
            Log::error('[Clinic Push] تعذّر الاتصال بـ Firebase.', ['error' => $exception->getMessage()]);

            return false;
        }

        if ($response->successful()) {
            return true;
        }

        // 404 وحده قد يعني خطأ في إعداد المشروع، لذلك لا يُحذف الجهاز إلا بهذا السبب تحديداً
        if (collect($response->json('error.details'))->contains('errorCode', 'UNREGISTERED')) {
            $device->delete();

            return false;
        }

        Log::warning('[Clinic Push] رفض Firebase الإشعار.', [
            'device_id' => $device->id,
            'status'    => $response->status(),
            'reason'    => $response->json('error.status'),
        ]);

        return false;
    }

    private function credentials(): array
    {
        $credentials = json_decode((string) file_get_contents((string) config('clinic.patient_app.notifications.firebase_credentials')), true);

        if (! isset($credentials['project_id'], $credentials['client_email'], $credentials['private_key'])) {
            throw new RuntimeException('ملف حساب خدمة Firebase غير صالح.');
        }

        return $credentials;
    }

    private function accessToken(array $credentials): string
    {
        return Cache::remember('clinic:firebase_token:' . md5($credentials['client_email']), now()->addMinutes(50), function () use ($credentials): string {
            $issuedAt = time();
            $unsigned = $this->encode(['alg' => 'RS256', 'typ' => 'JWT']) . '.' . $this->encode([
                'iss'   => $credentials['client_email'],
                'scope' => self::SCOPE,
                'aud'   => self::TOKEN_URL,
                'iat'   => $issuedAt,
                'exp'   => $issuedAt + 3600,
            ]);

            if (! openssl_sign($unsigned, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('تعذّر توقيع طلب Firebase.');
            }

            return (string) Http::asForm()->timeout(8)->post(self::TOKEN_URL, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $unsigned . '.' . $this->base64Url($signature),
            ])->throw()->json('access_token');
        });
    }

    private function encode(array $payload): string
    {
        return $this->base64Url((string) json_encode($payload));
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
