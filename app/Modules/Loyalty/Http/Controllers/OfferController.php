<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Loyalty\Enums\OfferStatus;
use App\Modules\Loyalty\Http\Requests\SaveOfferRequest;
use App\Modules\Loyalty\Http\Resources\OfferResource;
use App\Modules\Loyalty\Models\Offer;
use App\Modules\Loyalty\Services\OfferPreviewService;
use App\Modules\Loyalty\Services\OfferService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OfferController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected OfferService $service
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Offer::class);

        $status = OfferStatus::tryFrom((string) $request->input('status'));

        return OfferResource::collection(
            Offer::query()
                ->with('segments')
                ->withCount('uses')
                ->when($request->filled('search'), fn ($q) => $q->where(fn ($s) => $s
                    ->where('name', 'like', "%{$request->input('search')}%")
                    ->orWhere('code', 'like', "%{$request->input('search')}%")))
                ->when($status, fn ($q) => $q->inStatus($status))
                ->when($request->filled('type'), fn ($q) => $q->where('type', $request->input('type')))
                ->when($request->filled('segment_id'), fn ($q) => $q->whereHas('segments', fn ($s) => $s->whereKey($request->integer('segment_id'))))
                ->orderByDesc('id')
                ->paginate(min(100, max(1, $request->integer('per_page', 15))))
        );
    }

    public function show(Offer $offer): OfferResource
    {
        $this->authorize('view', $offer);

        return $this->resource($offer);
    }

    public function store(SaveOfferRequest $request): JsonResponse
    {
        $this->authorize('create', Offer::class);

        return $this->resource($this->service->create($request->validated(), $request->user()->id))
            ->additional(['message' => 'تمت إضافة العرض.'])
            ->response()
            ->setStatusCode(201);
    }

    public function update(SaveOfferRequest $request, Offer $offer): OfferResource
    {
        $this->authorize('update', $offer);

        return $this->resource($this->service->update($offer, $request->validated(), $request->user()->id))
            ->additional(['message' => 'تم تحديث العرض.']);
    }

    public function destroy(Offer $offer): JsonResponse
    {
        $this->authorize('delete', $offer);

        $this->service->delete($offer);

        return response()->json(['message' => 'تم حذف العرض.']);
    }

    /**
     * أثر العرض على الربح قبل حفظه
     */
    public function preview(SaveOfferRequest $request, OfferPreviewService $preview): JsonResponse
    {
        $this->authorize('preview', Offer::class);

        return response()->json(['data' => $preview->preview($this->service->draft($request->validated()))]);
    }

    public function duplicate(Request $request, Offer $offer): JsonResponse
    {
        $this->authorize('create', Offer::class);

        return $this->resource($this->service->duplicate($offer, $request->user()->id))
            ->additional(['message' => 'تم نسخ العرض، ويبدأ غداً. راجعه وعدّله قبلها.'])
            ->response()
            ->setStatusCode(201);
    }

    public function stop(Request $request, Offer $offer): OfferResource
    {
        $this->authorize('stop', $offer);

        return $this->resource($this->service->stop($offer, $request->user()->id))->additional(['message' => 'تم إيقاف العرض.']);
    }

    protected function resource(Offer $offer): OfferResource
    {
        return new OfferResource($offer->load(['items.product', 'items.category', 'items.productUnit.unit', 'segments'])->loadCount('uses'));
    }
}
