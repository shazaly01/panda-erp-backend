<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Loyalty\Http\Requests\UpdateSettingsRequest;
use App\Modules\Loyalty\Http\Resources\SettingsResource;
use App\Modules\Loyalty\Models\LoyaltySettings;
use App\Modules\Loyalty\Services\LevelService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\DB;

class SettingsController extends Controller
{
    use AuthorizesRequests;

    public function show(): SettingsResource
    {
        $this->authorize('view', LoyaltySettings::class);

        return new SettingsResource(LoyaltySettings::current());
    }

    public function update(UpdateSettingsRequest $request, LevelService $levels): SettingsResource
    {
        $this->authorize('update', LoyaltySettings::class);

        $settings = DB::transaction(function () use ($request, $levels): LoyaltySettings {
            $settings = LoyaltySettings::current();
            $settings->update($request->validated() + ['updated_by' => $request->user()->id]);

            if ($settings->wasChanged(['level_basis', 'level_period_months'])) {
                $levels->refreshAll();
            }

            return $settings;
        });

        return (new SettingsResource($settings))->additional(['message' => 'تم حفظ إعدادات الولاء.']);
    }
}
