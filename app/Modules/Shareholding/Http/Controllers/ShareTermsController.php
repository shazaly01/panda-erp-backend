<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Shareholding\Http\Requests\StoreShareTermsRequest;
use App\Modules\Shareholding\Http\Resources\ShareTermsResource;
use App\Modules\Shareholding\Models\ShareTerms;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * القرار لا يُعدَّل بعد تسجيله: كل تغيير قرار جديد بتاريخ سريانه، والخطأ يُحذف ما لم يُستخدم
 */
class ShareTermsController extends Controller
{
    use AuthorizesRequests;

    public function index(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', ShareTerms::class);

        return ShareTermsResource::collection(
            ShareTerms::query()->withCount('subscriptions')->orderByDesc('effective_from')->orderByDesc('id')->get()
        )->additional(['current_id' => ShareTerms::effectiveOn(today()->toDateString())?->id]);
    }

    public function store(StoreShareTermsRequest $request): JsonResponse
    {
        $this->authorize('create', ShareTerms::class);

        $terms = ShareTerms::create([...$request->validated(), 'created_by' => $request->user()->id]);

        return (new ShareTermsResource($terms->refresh()))
            ->additional(['message' => 'تم تسجيل قرار قيمة السهم. لا يتأثر به ما اشتُري قبله.'])
            ->response()
            ->setStatusCode(201);
    }

    public function destroy(ShareTerms $shareTerms): JsonResponse
    {
        $this->authorize('delete', $shareTerms);

        if ($shareTerms->subscriptions()->withTrashed()->exists()) {
            return response()->json(['message' => 'لا يمكن حذف قرار اشتُريت أسهم بقيمته.'], 422);
        }

        $shareTerms->delete();

        return response()->json(['message' => 'تم حذف القرار.']);
    }
}
