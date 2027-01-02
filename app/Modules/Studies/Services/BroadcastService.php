<?php

declare(strict_types=1);

namespace App\Modules\Studies\Services;

use App\Modules\Studies\Models\AppDevice;
use App\Modules\Studies\Models\Broadcast;

class BroadcastService
{
    private const CHUNK = 50;

    /** أقل من دقيقة الجدولة، والباقي تكمله المرة التالية */
    private const MAX_SECONDS = 45;

    public function __construct(
        protected StudiesPushService $push
    ) {}

    /**
     * @return int عدد ما وصل إلى Firebase
     */
    public function dispatchQueued(): int
    {
        $deadline = microtime(true) + self::MAX_SECONDS;
        $sent = 0;

        foreach (Broadcast::query()->with('study')->where('status', Broadcast::QUEUED)->orderBy('id')->get() as $broadcast) {
            while (true) {
                if (microtime(true) >= $deadline) {
                    return $sent;
                }

                $devices = AppDevice::query()
                    ->where('id', '>', $broadcast->last_device_id)
                    ->when($broadcast->region_id, fn ($q, int $regionId) => $q->where('region_id', $regionId))
                    // من سجّل بعد كتابة الإشعار لا يخصه
                    ->where('created_at', '<=', $broadcast->created_at)
                    ->orderBy('id')
                    ->limit(self::CHUNK)
                    ->get();

                if ($devices->isEmpty()) {
                    $broadcast->update(['status' => Broadcast::SENT, 'sent_at' => now()]);

                    break;
                }

                $result = $this->push->send($devices, $broadcast->title, $broadcast->body, array_filter([
                    'type'     => $broadcast->study_id ? 'study' : 'general',
                    'study_id' => $broadcast->study_id,
                ]));

                // خدمة Firebase نفسها متعطلة: يبقى الإشعار منتظراً ولا تضيع هذه الدفعة
                if ($result === null) {
                    return $sent;
                }

                $broadcast->update([
                    'last_device_id' => $devices->last()->id,
                    'sent_count'     => $broadcast->sent_count + $result,
                    'failed_count'   => $broadcast->failed_count + $devices->count() - $result,
                ]);
                $sent += $result;
            }
        }

        return $sent;
    }
}
