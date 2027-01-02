<?php

declare(strict_types=1);

namespace App\Modules\Studies\Services;

use App\Modules\Studies\Models\AppDevice;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * إرسال إشعارات تطبيق الدراسات عبر Firebase (HTTP v1) بحساب خدمة خاص به، مستقل عن تطبيق العيادات
 */
class StudiesPushService
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const TTL_SECONDS = 86400;

    public function isConfigured(): bool
    {
        $path = config('studies.firebase_credentials');

        return is_string($path) && $path !== '' && is_readable($path);
    }

    /**
     * يرسل للأجهزة معاً، ويحذف ما أُزيل منه التطبيق
     *
     * @param Collection<int, AppDevice> $devices
     * @param array<string, mixed> $data
     * @return int|null عدد الناجح، أو null إذا تعطلت الخدمة كلها فيُعاد لاحقاً
     */
    public function send(Collection $devices, string $title, string $body, array $data): ?int
    {
        try {
            $credentials = $this->credentials();
            $token = $this->accessToken($credentials);
        } catch (Throwable $exception) {
            Log::error('[Studies Push] تعذّر الدخول إلى Firebase.', ['error' => $exception->getMessage()]);

            return null;
        }

        $url = "https://fcm.googleapis.com/v1/projects/{$credentials['project_id']}/messages:send";
        $responses = Http::pool(fn (Pool $pool) => $devices->map(fn (AppDevice $device) => $pool->as((string) $device->id)
            ->withToken($token)
            ->acceptJson()
            ->timeout(8)
            ->post($url, ['message' => [
                'fid'          => $device->fcm_token,
                'notification' => ['title' => $title, 'body' => $body],
                'data'         => array_map('strval', $data),
                'android'      => ['ttl' => self::TTL_SECONDS . 's'],
            ]]))->all());

        $sent = 0;
        $isServiceDown = true;
        foreach ($devices as $device) {
            $response = $responses[(string) $device->id] ?? null;
            if (! $response instanceof Response) {
                continue;
            }
            if ($response->successful()) {
                $sent++;
                $isServiceDown = false;

                continue;
            }

            // 404 وحده قد يعني خطأ في إعداد المشروع، لذلك لا يُحذف الجهاز إلا بهذا السبب تحديداً
            if (collect($response->json('error.details'))->contains('errorCode', 'UNREGISTERED')) {
                $device->delete();
                $isServiceDown = false;

                continue;
            }

            // عنوان جهاز غير صالح يخصه وحده، أما رفض الصلاحية أو الضغط فيخص الخدمة
            $isServiceDown = $isServiceDown && $response->status() !== 400;
            Log::warning('[Studies Push] رفض Firebase الإشعار.', [
                'device_id' => $device->id,
                'status'    => $response->status(),
                'reason'    => $response->json('error.status'),
            ]);
        }

        return $isServiceDown ? null : $sent;
    }

    private function credentials(): array
    {
        $credentials = json_decode((string) file_get_contents((string) config('studies.firebase_credentials')), true);

        if (! isset($credentials['project_id'], $credentials['client_email'], $credentials['private_key'])) {
            throw new RuntimeException('ملف حساب خدمة Firebase غير صالح.');
        }

        return $credentials;
    }

    private function accessToken(array $credentials): string
    {
        return Cache::remember('studies:firebase_token:' . md5($credentials['client_email']), now()->addMinutes(50), function () use ($credentials): string {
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
