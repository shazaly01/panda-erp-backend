<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Studies\Http\Requests\UpdateSettingsRequest;
use App\Modules\Studies\Models\StudySettings;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;

class SettingsController extends Controller
{
    use AuthorizesRequests;

    public function show(): JsonResponse
    {
        $this->authorize('settings', StudySettings::class);

        return response()->json(['data' => $this->data(StudySettings::current())]);
    }

    public function update(UpdateSettingsRequest $request): JsonResponse
    {
        $this->authorize('settings', StudySettings::class);

        $settings = StudySettings::current();
        $settings->update($request->validated() + ['updated_by' => $request->user()->id]);

        return response()->json(['data' => $this->data($settings), 'message' => 'تم حفظ الإعدادات.']);
    }

    private function data(StudySettings $settings): array
    {
        return [
            'estimate_threshold_percent' => (float) $settings->estimate_threshold_percent,
        ] + $settings->only(['whatsapp_phone', 'app_url', 'disclaimer', 'commission_notice']);
    }
}
