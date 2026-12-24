<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Services;

use App\Modules\Clinic\Support\PhoneNumber;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * إرسال رسائل المرضى عبر BrqSMS بنفس إعدادات النظام (services.brqsms).
 */
class PatientSmsService
{
    private const ENDPOINT = 'https://dash.brqsms.com/api/v3/sms/send';

    public function send(string $normalizedPhone, string $message): bool
    {
        $token = config('services.brqsms.api_token');
        $senderId = config('services.brqsms.sender_id');

        if (! $token || ! $senderId) {
            Log::critical('[Clinic SMS] إعدادات BrqSMS غير مكتملة.');

            return false;
        }

        $recipient = config('clinic.patient_app.otp.sms_phone_format') === 'local'
            ? PhoneNumber::toLocal($normalizedPhone)
            : $normalizedPhone;

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(10)
                ->post(self::ENDPOINT, [
                    'recipient' => $recipient,
                    'sender_id' => $senderId,
                    'type'      => 'plain',
                    'message'   => $message,
                ]);
        } catch (Throwable $exception) {
            Log::error('[Clinic SMS] تعذّر الاتصال بمزود الرسائل.', [
                'phone' => PhoneNumber::mask($normalizedPhone),
                'error' => $exception::class,
            ]);

            return false;
        }

        if ($response->failed() || $response->json('status') !== 'success') {
            Log::error('[Clinic SMS] رفض مزود الرسائل الطلب.', [
                'phone'  => PhoneNumber::mask($normalizedPhone),
                'status' => $response->status(),
                'reason' => $response->json('message'),
            ]);

            return false;
        }

        return true;
    }
}
