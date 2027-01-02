<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Studies\Enums\StudyStatus;
use App\Modules\Studies\Http\Requests\App\RegionQueryRequest;
use App\Modules\Studies\Http\Requests\App\StoreDeviceRequest;
use App\Modules\Studies\Http\Requests\App\StoreLeadRequest;
use App\Modules\Studies\Models\AppDevice;
use App\Modules\Studies\Models\Region;
use App\Modules\Studies\Models\Study;
use App\Modules\Studies\Models\StudySettings;
use App\Modules\Studies\Services\LeadService;
use App\Modules\Studies\Services\StudyPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * مسارات التطبيق العام دون دخول. تقرأ الدراسات المنشورة وحدها، ولا تلمس المشاريع ولا المساهمين ولا الموردين.
 */
class StudiesAppController extends Controller
{
    public function home(): JsonResponse
    {
        $settings = StudySettings::current();

        return response()->json(['data' => [
            'regions'           => Region::query()->active()->ordered()->get(['id', 'name']),
            'app_url'           => $settings->app_url,
            'disclaimer'        => $settings->disclaimer,
            'commission_notice' => $settings->commission_notice,
        ]]);
    }

    public function studies(RegionQueryRequest $request, StudyPresenter $presenter): JsonResponse
    {
        return response()->json(['data' => $presenter->cards($request->region())]);
    }

    public function study(RegionQueryRequest $request, Study $study, StudyPresenter $presenter): JsonResponse
    {
        $region = $request->region();
        $detail = $study->status === StudyStatus::Published && $study->regions()->whereKey($region->id)->exists()
            ? $presenter->detail($study, $region)
            : null;

        return $detail !== null
            ? response()->json(['data' => $detail])
            : response()->json(['message' => 'الدراسة غير متاحة في ولايتك الآن.', 'code' => 'study_unavailable'], 404);
    }

    public function photo(string $file): StreamedResponse
    {
        $path = Study::PHOTO_DIRECTORY . '/' . $file;

        abort_unless(Study::where('image_path', $path)->exists() && Storage::disk('private')->exists($path), 404, 'الصورة غير موجودة.');

        return Storage::disk('private')->response($path, null, [
            'Cache-Control'          => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function storeLead(StoreLeadRequest $request, LeadService $leads): JsonResponse
    {
        $lead = $leads->receive($request->validated());

        return response()->json([
            'data'    => ['number' => $lead->id, 'whatsapp_url' => $leads->whatsappUrl($lead)],
            'message' => "وصلنا طلبك ورقمه {$lead->id}.",
        ], $lead->wasRecentlyCreated ? 201 : 200);
    }

    public function storeDevice(StoreDeviceRequest $request): JsonResponse
    {
        AppDevice::updateOrCreate(
            ['fcm_token' => $request->validated('fcm_token')],
            $request->safe()->except('fcm_token') + ['last_seen_at' => now()]
        );

        return response()->json(['message' => 'تم تسجيل الجهاز لاستقبال الإشعارات.']);
    }
}
